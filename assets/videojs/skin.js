// Site CSS does not reach the skins' shadow stylesheet (Video.js keeps these properties
// internal), so these rules go into it: the controls and menus follow the player's corner
// radius, the centre play button shows at once on load instead of fading in after the
// native controls disappear (its fades resume once playback starts), and the duration
// label under it shows until playback starts.
const rules = [
    '.media-skin { --media-control-radius: var(--media-border-radius); --media-popup-radius: var(--media-border-radius); --media-menu-item-radius: var(--media-border-radius); }',
    '.media-skin .video-controls-center:not([data-started]) { transition: none; }',
    '.media-skin:has(media-controls:not([data-started])) ::slotted(.video-duration) { display: block !important; }',
];

for (const tag of ['video-skin', 'live-video-skin']) {
    customElements.whenDefined(tag).then((skin) => {
        rules.forEach((rule) => skin.styles.insertRule?.(rule, skin.styles.cssRules.length));
    });
}
