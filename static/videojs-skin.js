// The skins set the radius of their controls and menus in their own shadow stylesheet,
// where the site CSS does not reach (Video.js keeps these properties internal). Add the
// site radius to that shared stylesheet, so the control bar matches the player corners.
for (const tag of ['video-skin', 'live-video-skin']) {
    customElements.whenDefined(tag).then((skin) => {
        skin.styles?.insertRule?.(
            '.media-skin { --media-control-radius: var(--radius-sm); --media-popup-radius: var(--radius-sm); --media-menu-item-radius: var(--radius-sm); }',
            skin.styles.cssRules.length,
        );
    });
}
