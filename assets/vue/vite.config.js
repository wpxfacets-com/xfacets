import { fileURLToPath, URL } from 'url'
import { resolve } from "path";

import { defineConfig, splitVendorChunkPlugin, /*loadEnv*/ } from 'vite'
import vue from '@vitejs/plugin-vue'

// Vite build config for the plugin's Vue apps. Each app is built as its OWN single-entry bundle,
// selected via the `VITE_ENTRY` env var — build.mjs runs this config once per entry, and explains
// why in full. The short version: WordPress enqueues these as classic scripts, so each bundle is
// wrapped in an IIFE to keep its top-level names out of global scope; Rollup won't emit IIFE for
// a code-splitting build, and two entries in one build IS code splitting.
//
// Building them together was measured and rejected: it produces an unconditional shared Vue
// chunk. Some frontend apps now can share a page, but each is independently optional; separate
// bundles let WordPress enqueue only the facets or Search Bar used by that page.
//
// Add a new app to ENTRIES and build.mjs picks it up — no package.json change needed.
// https://vitejs.dev/config/
export const ENTRIES = {
  'facets': '/src/apps/facets.js',
  'query-debugger': '/src/apps/query-debugger.js',
  'search-bar': '/src/apps/search-bar.js',
  'filter-forms-admin': '/src/apps/admin/filter-forms-admin.js',
  'settings-admin': '/src/apps/admin/settings-admin.js',
  'elastic-server-admin': '/src/apps/admin/elastic-server-admin.js',
  'sync-admin': '/src/apps/admin/sync-admin.js',
  'sync-status-admin': '/src/apps/admin/sync-status-admin.js',
  'edit-product-admin': '/src/apps/admin/edit-product.js',
}

export default defineConfig( ({ command, mode }) => {

  const entry = process.env.VITE_ENTRY || 'facets'

  return {
    mode: 'development',
    plugins: [vue(), /*splitVendorChunkPlugin()*/],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      }
    },
    define: {
      // 'process.env': import.meta.env,
      // 'process.env.NODE_ENV': import.meta.env.PROD ? 'production' : 'development',
      'process.env.NODE_ENV': JSON.stringify(mode),
    },
    build: {
      target: "es2018",
      // Each entry is built in its own invocation; don't wipe the previously built entry.
      emptyOutDir: false,
      // lib: {
      //   entry: resolve(__dirname, 'src/main.js'),
      //   name: 'GB24',
      //   // the proper extensions will be added
      //   // fileName: '-app',
      //   formats: ["umd"],
      // },
      sourcemap: true,
      // watch: {
      //   // https://rollupjs.org/guide/en/#watch-options
      // },
      rollupOptions: {
        // manualChunks: {
        //   'comps': [
        //     './src/UserDetails',
        //   ],
        // },
        output: {
          // Wrap each bundle in an IIFE so its (minified) top-level declarations stay
          // function-scoped and don't leak into the global scope — otherwise a local var the
          // minifier happens to name `wp`/`jQuery` collides with the WordPress globals.
          format: 'iife',
          chunkFileNames: '[name].min.js',
          // assetFileNames: '[name].[ext]',
          entryFileNames: '[name].min.js',
        },
        input: {
          [entry]: ENTRIES[entry],
        },
      }
    }
  }
})
