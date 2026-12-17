import Alpine from 'alpinejs';
import cardUploader from './cardUploader';

window.Alpine = Alpine;

Alpine.data('cardUploader', cardUploader);
Alpine.start();
