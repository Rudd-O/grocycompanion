import { copyFileSync, mkdirSync, readFileSync, readdirSync, rmSync } from 'fs'
import { resolve } from 'path'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Classic app layout: JS goes to js/<entry>.js and CSS to css/<entry>.css
// (no hashes), so the PHP templates can reference them statically.
//
// The server (Nextcloud v30–v35) loads *.js assets as classic
// <script defer> tags — only *.mjs files are loaded as ES modules.
// Each entry must therefore be a self-contained IIFE: no static
// import/export, no import.meta, no dynamic chunks. Rollup cannot
// combine multiple entries into one IIFE build (inlineDynamicImports
// forbids multiple inputs), so each entry is its own Vite build — see
// vite.config.js and vite.settings.config.js, which share this factory.
// inlineDynamicImports pulls the shared modules (including the locale
// chunks) into each entry.
//
// Rollup names the CSS after an internal chunk, so this small plugin
// rewrites each entry's CSS into css/ under the stable entry name
// after that entry's build. Each entry has its own component CSS (the
// entries import different subsets of @nextcloud/vue), so each entry
// keeps its own file; only the first build (the one that empties js/)
// may clear css/, or it would delete the other entry's file.

// Kept in sync with appinfo/info.xml (the Makefile reads it there too).
const APP_VERSION = (readFileSync(resolve(__dirname, 'appinfo/info.xml'), 'utf8')
	.match(/<version>(\S+)<\/version>/) ?? [])[1] ?? '0.0.0'

function placeCssAtStableNames(name, { emptyOutDir }) {
	const outDir = resolve(__dirname, 'js')
	const cssDir = resolve(__dirname, 'css')
	return {
		name: 'grocycompanion-css-names',
		apply: 'build',
		buildStart() {
			if (emptyOutDir) {
				// stale css from a previous build must not survive
				rmSync(cssDir, { recursive: true, force: true })
			}
		},
		writeBundle() {
			mkdirSync(cssDir, { recursive: true })
			const cssFiles = readdirSync(outDir).filter(f => f.endsWith('.css'))
			copyFileSync(resolve(outDir, cssFiles[0] || ''), resolve(cssDir, `${name}.css`))
			for (const file of cssFiles) {
				rmSync(resolve(outDir, file))
			}
		},
	}
}

export function entryConfig(name, entryFile, { emptyOutDir }) {
	return defineConfig({
		plugins: [vue(), placeCssAtStableNames(name, { emptyOutDir })],
		// @nextcloud/vue v9 reads the bare identifiers `appName` /
		// `appVersion` at import time (its utils/appName.ts wraps them in
		// try/catch and falls back to "missing-app-name" with a console
		// error) — they must be replaced at build time, as
		// @nextcloud/vite-config does. The version is read from info.xml
		// so it cannot drift from the app's version.
		define: {
			appName: JSON.stringify('grocycompanion'),
			appVersion: JSON.stringify(APP_VERSION),
		},
		build: {
			outDir: 'js',
			emptyOutDir,
			// Vite only emits CSS as a file for es/cjs outputs; for iife it
			// inlines the CSS into the JS (style tag injection). With
			// cssCodeSplit off the CSS is collected and written as its own
			// asset, which the PHP templates reference statically.
			cssCodeSplit: false,
			rollupOptions: {
				input: { [name]: resolve(__dirname, entryFile) },
				output: {
					format: 'iife',
					inlineDynamicImports: true,
					entryFileNames: '[name].js',
					assetFileNames: '[name][extname]',
				},
			},
		},
	})
}
