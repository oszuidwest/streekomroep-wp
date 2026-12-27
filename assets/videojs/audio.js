// One module per player: a file that fails to load stops the whole player, so
// static/videojs-fallback.js gives the native controls back. Dutch loads first.
import '@videojs/cdn/locales/nl';
import '@videojs/cdn/video';
import './skin.js';
