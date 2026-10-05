// Runtime UI bundle of the WooCommerce plugin.
//
// Inventoros imports dist/plugin.js while the plugin is active and calls this
// default export with an SDK scoped to the plugin (see the core guide,
// docs/PLUGIN_DEVELOPMENT.md, "The runtime bundle").
import { installMessages } from './i18n.js';
import './styles.css';

export default function setup(plugin) {
    installMessages(plugin);
}
