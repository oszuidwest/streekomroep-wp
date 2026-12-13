// The skins set the radius of their controls and menus inside their shadow root, where
// the site CSS does not reach (Video.js keeps these properties internal). Add the site
// radius to every skin once it is defined, so the control bar matches the player corners.
const corners = new CSSStyleSheet();
corners.replaceSync('.media-skin { --media-control-radius: var(--radius-sm); --media-popup-radius: var(--radius-sm); --media-menu-item-radius: var(--radius-sm); }');

for (const tag of ['video-skin', 'live-video-skin']) {
    customElements.whenDefined(tag).then(() => {
        document.querySelectorAll(tag).forEach((skin) => {
            skin.shadowRoot.adoptedStyleSheets = [...skin.shadowRoot.adoptedStyleSheets, corners];
        });
    });
}
