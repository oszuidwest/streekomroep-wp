// Every player wraps a native <video controls>, so it still plays without JavaScript.
// Video.js does not remove those controls (videojs/v10#1160), so they would show next to
// the skin. This script runs inline in the head: it removes them as the players are
// parsed, and puts them back once the player modules ran for any player that Video.js
// did not define (a file failed).
const zwPlayerSelector = ':is(video-player, live-video-player)';
const zwNativeControls = [];
const zwControlsObserver = new MutationObserver(() => {
    document.querySelectorAll(`${zwPlayerSelector} video[controls]`).forEach((video) => {
        video.controls = false;
        zwNativeControls.push(video);
    });
});
zwControlsObserver.observe(document.documentElement, {childList: true, subtree: true});

// Module scripts run before DOMContentLoaded.
addEventListener('DOMContentLoaded', () => {
    zwControlsObserver.disconnect();
    for (const video of zwNativeControls) {
        video.controls = !video.matches(`${zwPlayerSelector}:defined video`);
    }
});
