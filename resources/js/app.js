import './bootstrap';
import Alpine from 'alpinejs';

window.Alpine = Alpine;
Alpine.start();

// UI interactions are intentionally progressive-enhancement only.
// API credentials never enter the browser bundle.
