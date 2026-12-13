// One module per player, so a file that fails to load stops the whole player and
// static/videojs-fallback.js gives the native controls back. The locale comes first to
// avoid a flash of English labels.
import '@videojs/cdn/locales/nl';
import '@videojs/cdn/video';
import '@videojs/cdn/media/hlsjs-video';
import './skin.js';
