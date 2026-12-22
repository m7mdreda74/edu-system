import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    build: {
        rollupOptions: {
            output: {
                // Split stable vendor code from page code so a page change
                // does not bust the cache for Vue/Inertia, and the heavy
                // video player only loads with the pages that import it.
                manualChunks(id) {
                    if (!id.includes('node_modules')) return undefined;
                    if (id.includes('/plyr/')) return 'vendor-plyr';
                    // tus is only used by two teacher upload pages; keeping
                    // it in the shared vendor chunk shipped it to everyone.
                    if (id.includes('/tus-js-client/')) return 'vendor-tus';
                    if (
                        id.includes('/vue/') ||
                        id.includes('/@vue/') ||
                        id.includes('/@inertiajs/') ||
                        id.includes('/pinia/') ||
                        id.includes('/ziggy-js/')
                    ) {
                        return 'vendor-vue';
                    }
                    return 'vendor';
                },
            },
        },
    },
});
