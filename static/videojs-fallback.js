// Every player wraps a native <video controls>, so it still plays without JavaScript.
// With JavaScript the native controls would show until Video.js defines the player, a
// different play button that flashes before Video.js draws its own. This script runs
// inline in the head: it removes the native controls as the players are parsed, and
// puts them back on load for any player that Video.js did not define (a file failed).
const zwNativeControls = [];
const zwControlsObserver = new MutationObserver(() => {
    document.querySelectorAll('video-player video[controls], live-video-player video[controls]').forEach((video) => {
        video.removeAttribute('controls');
        zwNativeControls.push(video);
    });
});
zwControlsObserver.observe(document.documentElement, {childList: true, subtree: true});

addEventListener('load', () => {
    zwControlsObserver.disconnect();
    zwNativeControls.forEach((video) => {
        if (!customElements.get(video.closest('video-player, live-video-player')?.localName)) {
            video.setAttribute('controls', '');
        }
    });
});
