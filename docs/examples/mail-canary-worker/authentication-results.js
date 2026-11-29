// Reads the receiving side's SPF, DKIM and DMARC results from a raw mail's header block (RFC 5322, RFC 8601).
// Pure functions, so they run under Vitest and in the Cloudflare worker alike.

export const VERDICTS = new Set([
    'pass',
    'fail',
    'softfail',
    'neutral',
    'none',
    'temperror',
    'permerror',
]);

// Email Routing prepends this header itself; any other Authentication-Results may come from the sender.
export const TRUSTED_AUTHSERV_ID = 'mx.cloudflare.net';

// The header block is read up to this many bytes; Cloudflare's own header comes first.
export const MAX_HEADER_BYTES = 64 * 1024;

/** Reads the header block (up to the first empty line) from a byte stream such as message.raw, never more than maxBytes. */
export async function readHeaderBlock(stream, maxBytes = MAX_HEADER_BYTES) {
    const reader = stream.getReader();
    const decoder = new TextDecoder();
    let text = '';
    let bytes = 0;
    try {
        while (bytes < maxBytes) {
            const { done, value } = await reader.read();
            if (done) break;
            const chunk = value.subarray(0, maxBytes - bytes);
            bytes += chunk.byteLength;
            text += decoder.decode(chunk, { stream: true });
            if (/\r?\n\r?\n/.test(text)) break;
        }
    } finally {
        await reader.cancel().catch(() => {});
    }
    return headerBlock(text);
}

/** The text before the first empty line. */
export function headerBlock(text) {
    const end = text.search(/\r?\n\r?\n/);
    return end === -1 ? text : text.slice(0, end);
}

/** The first physical field with this name, unfolded (continuation lines start with a space or tab), or null. */
export function firstField(block, name) {
    const lines = block.split(/\r?\n/);
    for (let index = 0; index < lines.length; index++) {
        // Name and colon only: the value may hold any character (U+2028 included), so a match never depends on it.
        const field = /^([\x21-\x39\x3b-\x7e]+)[ \t]*:/.exec(lines[index]);
        if (!field || field[1].toLowerCase() !== name.toLowerCase()) continue;
        let value = lines[index].slice(field[0].length);
        while (index + 1 < lines.length && /^[ \t]/.test(lines[index + 1])) {
            value += lines[++index];
        }
        return value;
    }
    return null;
}

/** SPF, DKIM and DMARC from the first Authentication-Results field, only when its authserv-id is exactly the trusted one. */
export function verdicts(block) {
    const result = { spf: null, dkim: null, dmarc: null };
    const field = firstField(block, 'authentication-results');
    if (field === null) return result;
    const parsed = parseAuthenticationResults(field);
    if (parsed === null || parsed.authservId !== TRUSTED_AUTHSERV_ID) {
        return result;
    }
    for (const { method, verdict } of parsed.results) {
        if (!(method in result) || !VERDICTS.has(verdict)) continue;
        // Several DKIM signatures: one passing signature authenticates the mail.
        if (result[method] === null || verdict === 'pass') {
            result[method] = verdict;
        }
    }
    return result;
}

/**
 * authserv-id [version] ( "; none" / 1*( ";" method[/version] "=" result ... ) ), with comments, quoted strings and
 * folding whitespace (RFC 8601 section 2.2). Returns null when the field does not follow that shape.
 */
export function parseAuthenticationResults(value) {
    const tokens = tokenize(value);
    if (tokens === null) return null;
    let position = 0;
    const authservId = tokens[position];
    if (authservId?.type !== 'word' && authservId?.type !== 'quoted') {
        return null;
    }
    position++;
    if (
        tokens[position]?.type === 'word' &&
        /^\d+$/.test(tokens[position].text)
    ) {
        position++;
    }
    const results = [];
    while (position < tokens.length) {
        // After the authserv-id and version only ";"-separated resinfo may follow ("; none" included).
        if (tokens[position].type !== ';') return null;
        position++;
        const resinfo = [];
        while (position < tokens.length && tokens[position].type !== ';') {
            resinfo.push(tokens[position++]);
        }
        const spec = methodSpec(resinfo);
        if (spec !== null) results.push(spec);
    }
    return { authservId: authservId.text, results };
}

/** method [ "/" version ] "=" result, from the first tokens of one resinfo; the rest (reason, properties) is ignored. */
function methodSpec(tokens) {
    const [method, ...rest] = tokens;
    if (method?.type !== 'word') return null;
    let position = 0;
    if (
        rest[position]?.text === '/' &&
        /^\d+$/.test(rest[position + 1]?.text ?? '')
    ) {
        position += 2;
    }
    if (rest[position]?.text !== '=' || rest[position + 1]?.type !== 'word') {
        return null;
    }
    return {
        method: method.text.toLowerCase(),
        verdict: rest[position + 1].text.toLowerCase(),
    };
}

/** Words, quoted strings and the specials ";", "=", "/"; comments and whitespace dropped. Null on an unbalanced field. */
function tokenize(value) {
    const tokens = [];
    let index = 0;
    while (index < value.length) {
        const char = value[index];
        if (/\s/.test(char)) {
            index++;
        } else if (char === '(') {
            let depth = 0;
            for (; index < value.length; index++) {
                if (value[index] === '\\') index++;
                else if (value[index] === '(') depth++;
                else if (value[index] === ')' && --depth === 0) break;
            }
            if (depth !== 0) return null;
            index++;
        } else if (char === '"') {
            let text = '';
            index++;
            while (index < value.length && value[index] !== '"') {
                if (value[index] === '\\') index++;
                text += value[index++] ?? '';
            }
            if (index >= value.length) return null;
            index++;
            tokens.push({ type: 'quoted', text });
        } else if (char === ';' || char === '=' || char === '/') {
            tokens.push({ type: char === ';' ? ';' : 'special', text: char });
            index++;
        } else {
            const word = /^[^\s();="/]+/.exec(value.slice(index))[0];
            tokens.push({ type: 'word', text: word });
            index += word.length;
        }
    }
    return tokens;
}
