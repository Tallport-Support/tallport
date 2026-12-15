import { listenForBusyButtons } from './busy.js';
import { listenForDialogFrames, listenForNamedDialogs } from './dialog.js';
import { listenForDisabledControls } from './disabled.js';
import { listenForRemoteDialogs } from './remote-dialog.js';

let listening = false;

/**
 * What FruitUI listens for at the document, once per page: busy buttons and disabled controls that
 * ignore activation, named dialogs, dialogs opened from links, and Escape in a dialog's frame. The
 * Alpine plugin starts it; a page without Alpine calls it.
 */
export function listen() {
  if (listening || typeof window === 'undefined') return;
  listening = true;
  listenForNamedDialogs(window);
  listenForRemoteDialogs(document);
  listenForDialogFrames(document);
  listenForBusyButtons(document);
  listenForDisabledControls(document);
}
