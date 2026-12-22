import { mkdir, mkdtemp, readFile, readdir, rename, rm } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { build } from 'vite';

const live = resolve('public/build');
await mkdir(live, { recursive: true });
const staging = await mkdtemp(join(live, '.vite-'));

try {
    await build({ build: { outDir: staging } });

    const manifest = JSON.parse(await readFile(join(staging, 'manifest.json'), 'utf8'));
    const fonts = JSON.parse(await readFile(join(staging, 'fonts-manifest.json'), 'utf8'));
    const assets = await readdir(join(staging, 'assets'));
    const files = new Set(assets.map(name => 'assets/' + name));
    const required = [
        manifest['resources/css/app.css']?.file,
        manifest['resources/js/app.js']?.file,
        fonts.style?.file,
        ...Object.values(manifest).flatMap(entry => [entry.file, ...entry.css ?? [], ...entry.assets ?? []]),
    ];

    if (required.some(file => !files.has(file))) {
        throw new Error('Incomplete Vite build. Keeping the current manifests.');
    }

    // Keep previous hashes available to cached pages. Switch each manifest by same-filesystem rename.
    await mkdir(join(live, 'assets'), { recursive: true });
    for (const name of assets) {
        await rename(join(staging, 'assets', name), join(live, 'assets', name));
    }
    for (const name of ['fonts-manifest.json', 'manifest.json']) {
        await rename(join(staging, name), join(live, name));
    }
} finally {
    await rm(staging, { recursive: true, force: true });
}
