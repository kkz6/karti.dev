import path from 'node:path';
import process from 'node:process';
import ts from 'typescript';

// Resolve imports against the full project, but enforce diagnostics within billing first.
const root = process.cwd();
const host = { getCanonicalFileName: (file) => file, getCurrentDirectory: () => root, getNewLine: () => '\n' };
const config = ts.getParsedCommandLineOfConfigFile(
    'tsconfig.json',
    {},
    {
        ...ts.sys,
        onUnRecoverableConfigFileDiagnostic(diagnostic) {
            throw new Error(ts.formatDiagnostics([diagnostic], host));
        },
    },
);

const program = ts.createProgram(config.fileNames, config.options);
const directory = path.resolve('modules/billing/resources/js') + path.sep;
const files = program.getSourceFiles().filter((file) => path.resolve(file.fileName).startsWith(directory));
if (!files.length) throw new Error('No billing TypeScript sources found.');

const diagnostics = [
    ...config.errors,
    ...program.getOptionsDiagnostics(),
    ...program.getGlobalDiagnostics(),
    ...files.flatMap((file) => [...program.getSyntacticDiagnostics(file), ...program.getSemanticDiagnostics(file)]),
];
if (diagnostics.length) {
    process.stderr.write(ts.formatDiagnostics(diagnostics, host));
    process.exitCode = 1;
}
