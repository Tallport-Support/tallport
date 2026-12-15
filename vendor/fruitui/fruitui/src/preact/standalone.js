/**
 * The prebuilt preact.global.js, for a page that can't have an import map or a bundler, such as a chat
 * window other websites serve as one file: Preact itself, its hooks and htm's `html`, with the
 * components, as window.FruitUI. Everywhere else, index.js leaves them to the host.
 */
export * from 'preact';
export * from 'preact/hooks';
export { html } from 'htm/preact';
export * from './index.js';
