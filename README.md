# docx-processor

[![Checks](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml/badge.svg?branch=main)](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml)
[![PHP](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fjaggx%2Fdocx-processor%2Fmain%2Fcomposer.json&query=%24.require.php&label=php&color=777bb4)](composer.json)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon.dist)
[![License](https://img.shields.io/github/license/jaggx/docx-processor)](LICENSE)

A PHP library for processing Word (`.docx`) documents. Requires PHP 8.4.1 or later.

## Development

```bash
composer install
composer check    # everything below
composer cs       # PSR-12 check (composer cs:fix to fix)
composer stan     # PHPStan
composer test     # Pest
```
