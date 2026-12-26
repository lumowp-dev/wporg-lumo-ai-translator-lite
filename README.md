# Auto AI Translator for WPML

Connect WPML translation jobs to your own OpenAI API account, with a background queue and job logs.

[Install from WordPress.org](https://wordpress.org/plugins/lumo-ai-translator-lite/) · [Product information at LumoWP](https://lumowp.com/product/lumo-wpml-ai-translation-addon-automate-your-multilingual-site-with-openai-claude-mistral-grok/)

## Included features

- Process translation jobs from WPML using your own OpenAI API account.
- Use a background queue with job progress, retry and resume controls.
- Set translation instructions and review job logs.

## Requirements

- WordPress 6.0 or newer.
- PHP 7.4 or newer.
- WPML Multilingual CMS and Translation Management are required.
- An OpenAI account and API key are required. API usage is billed separately by the provider.

## Installation

Install and update the free plugin through [WordPress.org](https://wordpress.org/plugins/lumo-ai-translator-lite/). The [published plugin readme](plugin/readme.txt) contains setup instructions, screenshots, external-service disclosures where applicable, and the changelog.

For a manual source installation, copy the contents of this repository's `plugin/` directory into `wp-content/plugins/lumo-ai-translator-lite/`, then activate the plugin in WordPress. GitHub's repository ZIP contains additional repository files; use the WordPress.org ZIP for a normal dashboard upload.

## Source and contributions

The `plugin/` directory matches the public WordPress.org distribution for version 3.21.1. See [release-source.json](release-source.json) for the package checksum and per-file manifest. WordPress.org remains the installation and update channel; GitHub contains the corresponding public source.

For a bug report, include the plugin, WordPress and PHP versions, relevant dependencies and clear reproduction steps. Remove API keys, customer records and other private data. Pull requests are welcome; a merge here does not automatically publish an update to WordPress.org.

## License

GPL-2.0-or-later, as declared in the plugin's published headers and readme. Existing copyright and third-party notices are preserved. See [LICENSE](LICENSE).
