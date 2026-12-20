# edit

A minimal real-time collaborative text editor with shared syntax highlighting powered by Highlight.js.

## Run

Copy `index.php` and `vendor/` into a directory on an existing PHP-enabled web server. Requires PHP 8.1 or later and a writable system temporary directory.

Open `/edit/` for the default document or `/edit/#notes` for a named document, assuming you installed it in the `edit` directory. Share the URL to edit together.

Highlight.js is bundled locally. No dependency installation is required.

## Limits

- 10,000 characters per document.
- 10 documents per creator IP address.
- 100 documents total.

The oldest applicable document is deleted when creating a document would exceed a count limit. Documents are stored temporarily and accessible to anyone with their URL.
