import { entryConfig } from './vite.shared.js'

// The app page entry. Built first (it empties js/, so stale chunks from
// older builds do not ship); the settings entry is vite.settings.config.js.
export default entryConfig('grocycompanion-main', 'src/main.js', { emptyOutDir: true })
