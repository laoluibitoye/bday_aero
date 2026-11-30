import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Real, working build config — replaces the previous package.json's gulp
// declaration, which had no gulpfile.js anywhere in the repo and no
// build/watch npm scripts, so it never actually ran from this snapshot.
//
// Output goes to assets/build/ with content hashes + a manifest.json,
// consumed by inc/enqueue.php via wp_enqueue_style/wp_enqueue_script — the
// real fix for the old inline-PHP-include pattern (CSS/JS wrapped in .php
// files and include()'d directly into every page's <head>, bypassing HTTP
// caching entirely).
//
// react() only applies to the admin-app entry below (its plugin transform
// is a no-op on plain .js/.scss) — added when the AeroPaywall add-on's
// wp-admin screen was ported from the retired connector-plugin's React
// app (class-admin-ui.php), same Vite/React pairing that app already used.
export default defineConfig({
	plugins: [react()],
	base: '/wp-content/themes/Bday_Aero/assets/build/',
	// Copied verbatim into outDir on every build (unhashed — referenced by
	// fixed path from PHP, e.g. assets/build/images/bd-logo.png). Anything
	// that needs cache-busting/hashing belongs in an entry above instead,
	// not here.
	publicDir: 'assets/src/public',
	build: {
		outDir: 'assets/build',
		emptyOutDir: true,
		manifest: true,
		// No <link rel="modulepreload"> helper. It would preload the newsletter UI chunk by the
		// absolute `base` above (/wp-content/themes/Bday_Aero/…), but on businessday.ng the theme
		// folder is bday_aero and the server is case-sensitive: the preload 404s, and Vite 5 then
		// rejects the dynamic import, so the pop-up would never load. The import itself is
		// relative (./ui.[hash].js) and works from any folder name.
		modulePreload: false,
		rollupOptions: {
			input: {
				main: 'assets/src/scss/main.scss',
				script: 'assets/src/js/script.js',
				// The newsletter bootstrap (addons/newsletter-fluentcrm/includes/service.php). Its form and
				// pop-up code (newsletter/ui.js) is a dynamic import, so Vite emits it as a separate chunk
				// that only loads when something is actually shown.
				newsletter: 'assets/src/js/newsletter/index.js',
				'admin-app': 'assets/src/js/admin-app/main.tsx',
			},
			output: {
				// Default ES module output (Rollup's 'iife' format doesn't
				// support multiple entry points, which this config has).
				// script.js reads the global $/jQuery that wp_enqueue_script('jquery')
				// sets up (see inc/enqueue.php) — module scope doesn't stop it from
				// reading that global, and inc/enqueue.php adds type="module" to
				// this bundle's <script> tag via the script_loader_tag filter.
				entryFileNames: 'js/[name].[hash].js',
				chunkFileNames: 'js/[name].[hash].js',
				assetFileNames: (assetInfo) => {
					if (assetInfo.name && assetInfo.name.endsWith('.css')) {
						return 'css/[name].[hash][extname]';
					}
					return 'assets/[name].[hash][extname]';
				},
			},
		},
	},
});
