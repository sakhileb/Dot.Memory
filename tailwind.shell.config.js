/**
 * EA-8: the signed-in console's utility classes, compiled at build time. This replaces the runtime Tailwind CDN
 * script (cdn.tailwindcss.com) the layout used to load in production: a third-party script on every page, and the
 * reason the CSP had to allow it. Same settings the CDN was given: class-based dark mode, no preflight (the layout's
 * own tokens and base styles own the page), no plugins.
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    darkMode: 'class',
    corePlugins: { preflight: false },
    content: [
        './resources/views/**/*.blade.php',
        './vendor/laravel/jetstream/**/*.blade.php',
        './app/Livewire/**/*.php',
    ],
    plugins: [],
};
