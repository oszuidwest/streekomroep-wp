// The skins keep their styling in their own shadow stylesheet, where the site CSS does
// not reach (Video.js keeps these properties internal), so add these rules to it:
// - the site radius for the control bar, its buttons and menus, like the player corners;
// - the centre play button shows at once on page load instead of fading in, so it does
//   not flash right after the native one it replaces. Its fades resume once playback
//   starts.
const rules = [
    '.media-skin { --media-control-radius: var(--radius-sm); --media-popup-radius: var(--radius-sm); --media-menu-item-radius: var(--radius-sm); }',
    '.media-skin .video-controls-center:not([data-started]) { transition: none; }',
];

for (const tag of ['video-skin', 'live-video-skin']) {
    customElements.whenDefined(tag).then((skin) => {
        rules.forEach((rule) => skin.styles?.insertRule?.(rule, skin.styles.cssRules.length));
    });
}
