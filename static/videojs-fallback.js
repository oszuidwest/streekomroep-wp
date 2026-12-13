// Every player wraps a native <video controls>, so it still plays without JavaScript.
// Video.js does not remove those controls (videojs/v10#1160), so they would show next to
// the skin. This script runs inline in the head: it removes them as the players are
// parsed, and puts them back once the player modules ran for any player that Video.js
// did not define (a file failed).
const zwNativeControls = [];
const zwControlsObserver = new MutationObserver(() => {
    document.querySelectorAll('video-player video[controls], live-video-player video[controls]').forEach((video) => {
        video.removeAttribute('controls');
        zwNativeControls.push(video);
    });
});
zwControlsObserver.observe(document.documentElement, {childList: true, subtree: true});

// Module scripts run before DOMContentLoaded.
addEventListener('DOMContentLoaded', () => {
    zwControlsObserver.disconnect();
    zwNativeControls.forEach((video) => {
        if (!customElements.get(video.closest('video-player, live-video-player')?.localName)) {
            video.setAttribute('controls', '');
        }
    });
});
