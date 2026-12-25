// Runs inline in the head, before the first paint. static/site.js runs at the end of the
// body, which is too late: a visitor in dark mode would first see a light page.
document.documentElement.classList.toggle('dark', matchMedia('(prefers-color-scheme: dark)').matches);
try {
    if ('theme' in localStorage) {
        document.documentElement.classList.toggle('dark', localStorage.theme === 'dark');
    }
} catch {
    // Storage is blocked: keep the system preference.
}
