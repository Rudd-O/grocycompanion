import { entryConfig } from './vite.shared.js'

// The personal-settings entry. Must be built AFTER the main entry
// (vite.config.js), which empties the output directory first.
export default entryConfig('grocycompanion-settings', 'src/settings.js', { emptyOutDir: false })
