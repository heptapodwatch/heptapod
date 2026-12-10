import fs from 'node:fs';
import path from 'node:path';
import ts from 'typescript';

const root = process.argv[2] ?? process.cwd();
const references = [];
// Every string and template in shipped frontend code, so mail-only keys can be kept out of the browser catalog.
const literals = [];
const templates = [];
// The runtime import graph of shipped frontend code, so page-local catalog areas can be traced to the files that use them.
const imports = {};
const dynamicImports = [];
let dynamic = 0;
const sourceRoot = path.join(root, 'resources/js');
function resolveImport(from, specifier) {
    if (specifier.startsWith('virtual:')) return specifier;
    const base = specifier.startsWith('@/')
        ? path.join(sourceRoot, specifier.slice(2))
        : specifier.startsWith('.')
          ? path.resolve(path.dirname(from), specifier)
          : null;
    if (!base) return null;
    for (const suffix of [
        '',
        '.ts',
        '.tsx',
        '.js',
        '.jsx',
        '/index.ts',
        '/index.tsx',
    ])
        if (fs.statSync(base + suffix, { throwIfNoEntry: false })?.isFile())
            return path.relative(root, base + suffix);
    return null;
}
// An import the bundler keeps: a side-effect import, or one binding that is used outside type positions.
function isRuntimeImport(node, source) {
    const clause = node.importClause;
    if (!clause) return true;
    if (clause.isTypeOnly) return false;
    const names = [];
    if (clause.name) names.push(clause.name.text);
    const bindings = clause.namedBindings;
    if (bindings && ts.isNamespaceImport(bindings))
        names.push(bindings.name.text);
    if (bindings && ts.isNamedImports(bindings))
        for (const element of bindings.elements)
            if (!element.isTypeOnly) names.push(element.name.text);
    if (names.length === 0) return false;
    let used = false;
    function visit(child) {
        if (used || ts.isImportDeclaration(child)) return;
        if (ts.isIdentifier(child) && names.includes(child.text)) {
            let parent = child.parent;
            while (
                parent &&
                !ts.isTypeNode(parent) &&
                !ts.isInterfaceDeclaration(parent) &&
                !ts.isTypeAliasDeclaration(parent)
            )
                parent = parent.parent;
            if (!parent) used = true;
        }
        ts.forEachChild(child, visit);
    }
    visit(source);
    return used;
}
function scan(directory) {
    if (!fs.existsSync(directory)) return;
    for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
        const file = path.join(directory, entry.name);
        if (entry.isDirectory()) {
            if (!['node_modules', 'vendor', '.git'].includes(entry.name))
                scan(file);
        } else if (/\.[cm]?[jt]sx?$/.test(entry.name)) {
            const source = ts.createSourceFile(
                file,
                fs.readFileSync(file, 'utf8'),
                ts.ScriptTarget.Latest,
                true,
            );
            const shipped =
                file.startsWith(path.join(root, 'resources/js') + path.sep) &&
                !entry.name.includes('.test.');
            const line = (node) =>
                source.getLineAndCharacterOfPosition(node.getStart(source))
                    .line + 1;
            const reference = (literal) =>
                references.push({
                    file: path.relative(root, file),
                    line: line(literal),
                    key: literal.text,
                });
            // InputError translates its message: literal keys in its message branches count as t() keys.
            function messageLiterals(node) {
                if (ts.isStringLiteral(node)) reference(node);
                else if (
                    ts.isJsxExpression(node) ||
                    ts.isParenthesizedExpression(node)
                ) {
                    if (node.expression) messageLiterals(node.expression);
                } else if (ts.isConditionalExpression(node)) {
                    messageLiterals(node.whenTrue);
                    messageLiterals(node.whenFalse);
                } else if (
                    ts.isBinaryExpression(node) &&
                    node.operatorToken.kind ===
                        ts.SyntaxKind.QuestionQuestionToken
                )
                    messageLiterals(node.right);
            }
            const relative = path.relative(root, file);
            if (shipped) imports[relative] = [];
            function visit(node) {
                if (
                    shipped &&
                    (ts.isImportDeclaration(node) ||
                        ts.isExportDeclaration(node)) &&
                    node.moduleSpecifier &&
                    ts.isStringLiteral(node.moduleSpecifier) &&
                    (ts.isImportDeclaration(node)
                        ? isRuntimeImport(node, source)
                        : !node.isTypeOnly)
                ) {
                    const target = resolveImport(
                        file,
                        node.moduleSpecifier.text,
                    );
                    if (target) imports[relative].push(target);
                }
                if (
                    shipped &&
                    ts.isCallExpression(node) &&
                    node.expression.kind === ts.SyntaxKind.ImportKeyword &&
                    node.arguments[0] &&
                    ts.isStringLiteral(node.arguments[0])
                ) {
                    const target = resolveImport(file, node.arguments[0].text);
                    if (target) dynamicImports.push(target);
                }
                if (
                    shipped &&
                    (ts.isStringLiteral(node) ||
                        ts.isNoSubstitutionTemplateLiteral(node))
                )
                    literals.push({
                        file: path.relative(root, file),
                        line: line(node),
                        text: node.text,
                    });
                if (shipped && ts.isTemplateExpression(node))
                    templates.push({
                        file: path.relative(root, file),
                        line: line(node),
                        parts: [
                            node.head.text,
                            ...node.templateSpans.map(
                                (span) => span.literal.text,
                            ),
                        ],
                    });
                if (
                    ts.isJsxAttribute(node) &&
                    node.name.getText(source) === 'message' &&
                    node.initializer &&
                    node.parent.parent.tagName?.getText(source) === 'InputError'
                )
                    messageLiterals(node.initializer);
                if (ts.isCallExpression(node)) {
                    const callee = node.expression;
                    const name = ts.isIdentifier(callee)
                        ? callee.text
                        : ts.isPropertyAccessExpression(callee)
                          ? callee.name.text
                          : null;
                    if (['t', '__', 'trans'].includes(name)) {
                        const key = node.arguments[0];
                        if (key && ts.isStringLiteral(key)) {
                            reference(key);
                        } else {
                            dynamic++;
                        }
                    }
                }
                ts.forEachChild(node, visit);
            }
            visit(source);
        }
    }
}
for (const directory of ['resources/js', 'app', 'addons'])
    scan(path.join(root, directory));
console.log(
    JSON.stringify({
        references,
        literals,
        templates,
        imports,
        dynamicImports,
        dynamic,
    }),
);
