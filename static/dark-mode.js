// Runs inline in the head, before the first paint. static/site.js runs at the end of the
// body, which is too late: a visitor in dark mode would first see a light page.
{
    let theme;
    try {
        theme = localStorage.theme;
    } catch {
        // Storage is blocked: follow the system preference.
    }
    const dark = theme === 'dark'
        || (theme === undefined && matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
}
