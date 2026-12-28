document.documentElement.classList.toggle('dark', matchMedia('(prefers-color-scheme: dark)').matches);
try {
    if ('theme' in localStorage) {
        document.documentElement.classList.toggle('dark', localStorage.theme === 'dark');
    }
} catch {
    // Storage is blocked: keep the system preference.
}
