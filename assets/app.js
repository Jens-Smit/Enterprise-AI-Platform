import { Application } from '@hotwired/stimulus';
import ChatController from './controllers/chat_controller.js';
import ConfirmController from './controllers/confirm_controller.js';
import ClipboardController from './controllers/clipboard_controller.js';

const application = Application.start();
application.register('chat', ChatController);
application.register('confirm', ConfirmController);
application.register('clipboard', ClipboardController);