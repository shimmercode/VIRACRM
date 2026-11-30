/*
 * Axios is optional in this application.
 *
 * This file is concatenated into public/build/js/app.js, which the layout links
 * with a plain <script defer>. In a classic script an `import` statement is a
 * SyntaxError and the browser throws away the ENTIRE bundle — so this one line
 * disabled every interaction on every page: the drawer, the focus trap, the
 * aria-expanded updates, the mobile sign-out control. Nothing failed; the
 * behaviour was simply absent, and only a real browser could see it.
 *
 * The bundler now strips the import and leaves axios undefined. The guard
 * below is what makes that safe: without it the very next line would throw
 * `Cannot read properties of undefined` and kill every handler that follows it
 * in the concatenated file — the same class of failure, one line later.
 *
 * Requests that need axios use the feature when it is present and fall back
 * to native fetch otherwise; see forms.js and table-cards.js.
 */
if (typeof window.axios === 'undefined' && typeof axios !== 'undefined') {
    window.axios = axios;
}

if (window.axios) {
    window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
}
