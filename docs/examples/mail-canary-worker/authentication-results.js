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

// At most this many DKIM signatures are reported; Heptapod refuses more.
export const MAX_DKIM_DOMAINS = 10;

export const DMARC_POLICIES = new Set(['none', 'quarantine', 'reject']);

/**
 * SPF, DKIM and DMARC from the first Authentication-Results field, only when its authserv-id is exactly the trusted one,
 * with the domains they were checked for. Domains only: a local part or address never leaves the worker.
 */
export function authentication(block) {
    const result = {
        spf: null,
        dkim: null,
        dmarc: null,
        spf_domain: null,
        dkim_domains: [],
        from_domain: null,
        dmarc_policy: null,
    };
    const field = firstField(block, 'authentication-results');
    if (field === null) return result;
    const parsed = parseAuthenticationResults(field);
    if (parsed === null || parsed.authservId !== TRUSTED_AUTHSERV_ID) {
        return result;
    }
    let spfFromMailfrom = false;
    for (const { method, verdict, properties } of parsed.results) {
        if (!(method in result) || !VERDICTS.has(verdict)) continue;
        if (method === 'spf') {
            // DMARC checks SPF for the envelope sender (smtp.mailfrom), not for the HELO name: that entry decides.
            const mailfrom = properties['smtp.mailfrom'];
            if (mailfrom !== undefined && !spfFromMailfrom) {
                spfFromMailfrom = true;
                result.spf = verdict;
                result.spf_domain = domain(
                    mailfrom.slice(mailfrom.lastIndexOf('@') + 1),
                );
            } else if (
                !spfFromMailfrom &&
                (result.spf === null || verdict === 'pass')
            ) {
                result.spf = verdict;
            }
            continue;
        }
        // Every signature counts, one without a usable domain as null: Heptapod must not read it as absent.
        if (
            method === 'dkim' &&
            result.dkim_domains.length < MAX_DKIM_DOMAINS
        ) {
            result.dkim_domains.push({
                domain: domain(properties['header.d']),
                verdict,
            });
        }
        // Several DKIM signatures: one passing signature authenticates the mail.
        if (result[method] === null || verdict === 'pass') {
            result[method] = verdict;
            if (method === 'dmarc') {
                result.from_domain = domain(properties['header.from']);
                const policy = properties['policy.dmarc']?.toLowerCase();
                result.dmarc_policy = DMARC_POLICIES.has(policy)
                    ? policy
                    : null;
            }
        }
    }
    return result;
}

/** A lowercase domain name of at least two labels (letters, digits, hyphens, as in DNS A-labels), or null. */
function domain(value) {
    const name = value?.toLowerCase().replace(/\.$/, '');
    return name &&
        name.length <= 253 &&
        /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(
            name,
        )
        ? name
        : null;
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

/**
 * method [ "/" version ] "=" result, then the ptype.property = value pairs (the first of each name); a reason is ignored.
 * A value runs on over every token glued to it, so a mailbox such as dept.team=tag@bounce.example stays whole.
 */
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
    const verdict = rest[position + 1].text.toLowerCase();
    const properties = {};
    for (position += 2; position + 2 < rest.length; position++) {
        const [name, equals, value] = rest.slice(position, position + 3);
        if (
            name.type === 'word' &&
            name.text.includes('.') &&
            equals.text === '=' &&
            (value.type === 'word' || value.type === 'quoted')
        ) {
            let text = value.text;
            for (position += 3; rest[position]?.glued; position++) {
                text += rest[position].text;
            }
            properties[name.text.toLowerCase()] ??= text;
            position--;
        }
    }
    return { method: method.text.toLowerCase(), verdict, properties };
}

/**
 * Words, quoted strings and the specials ";", "=", "/"; comments and whitespace dropped, and each token marks whether it
 * directly follows the previous one (glued). Null on an unbalanced field.
 */
function tokenize(value) {
    const tokens = [];
    let index = 0;
    let glued = false;
    const push = (token) => {
        tokens.push({ ...token, glued });
        glued = true;
    };
    while (index < value.length) {
        const char = value[index];
        if (/\s/.test(char)) {
            glued = false;
            index++;
        } else if (char === '(') {
            glued = false;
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
            push({ type: 'quoted', text });
        } else if (char === ';' || char === '=' || char === '/') {
            push({ type: char === ';' ? ';' : 'special', text: char });
            index++;
        } else {
            const word = /^[^\s();="/]+/.exec(value.slice(index))[0];
            push({ type: 'word', text: word });
            index += word.length;
        }
    }
    return tokens;
}
