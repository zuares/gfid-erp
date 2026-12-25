import { readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';

const buildDirectory = resolve(process.argv[2] ?? 'public/build');
const manifest = JSON.parse(readFileSync(resolve(buildDirectory, 'manifest.json'), 'utf8'));
const entries = ['resources/css/app.css', 'resources/js/app.js', 'resources/js/design-system.jsx'];

for (const entry of entries) {
    if (!manifest[entry]?.file) {
        throw new Error(`Missing Vite manifest entry: ${entry}`);
    }
}

for (const [key, chunk] of Object.entries(manifest)) {
    for (const file of [chunk.file, ...(chunk.css ?? []), ...(chunk.assets ?? [])].filter(Boolean)) {
        if (!existsSync(resolve(buildDirectory, file))) {
            throw new Error(`Missing Vite asset for ${key}: ${file}`);
        }
    }
    for (const dependency of [...(chunk.imports ?? []), ...(chunk.dynamicImports ?? [])]) {
        if (!manifest[dependency]) {
            throw new Error(`Missing Vite dependency for ${key}: ${dependency}`);
        }
    }
}

console.log('Vite manifest and assets verified.');
