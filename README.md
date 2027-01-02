# docx-processor

[![Checks](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml/badge.svg?branch=main)](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml)
[![Packagist](https://img.shields.io/packagist/v/jaggx/docx-processor)](https://packagist.org/packages/jaggx/docx-processor)
[![PHP](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fjaggx%2Fdocx-processor%2Fmain%2Fcomposer.json&query=%24.require.php&label=php&color=777bb4)](composer.json)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon.dist)
[![License](https://img.shields.io/github/license/jaggx/docx-processor)](LICENSE)

Create Word documents from templates in PHP by filling in placeholders.

Design the document in Word, write placeholders such as `${customer}` where the data should go, and fill them in from PHP. The layout and styling stay in the template, so you can change them without touching the code.

- **Text:** replace placeholders in the body, headers, footers and text boxes.
- **Rich text:** set different style options for each piece of a value, and add links and breaks.
- **Images:** put a PNG, JPEG or GIF in place of a placeholder.
- **Lists:** put a bullet or numbered list in place of a placeholder.
- **Tables:** put a table in place of a placeholder.
- **Blocks:** clone, keep or remove whole parts of a document.

## Requirements

- PHP 8.4.1 or later
- The `dom` and `zip` extensions

## Installation

```bash
composer require jaggx/docx-processor
```

## Quick start

Create `letter.docx` in Word with this text:

```text
Dear ${customer},

Your order ${order} is on its way.
```

Then fill it in:

```php
use Jaggx\DocxProcessor\Template;

Template::open('letter.docx')
    ->setText('customer', 'Ada')
    ->setText('order', '1042')
    ->saveAs('letter-ada.docx');
```

The result on the saved document:

```text
Dear Ada,

Your order 1042 is on its way.
```

## Usage

The options of each method are described in its docblock. Placeholder names can contain letters, digits, `_`, `.` and `-`, and names that are not in the document are ignored.

### Text

```php
$document->setText('address', "1 Main Street\nLondon");

// Faster than a call for each
$document->setMultipleText([
    'customer' => 'Ada',
    'order' => '1042',
]);
```

### Rich text

Use a `RichText` instead of a string to format the pieces of a value. Formatting that you leave out follows the placeholder.

```php
use Jaggx\DocxProcessor\Content\RichText;

$document->setText(
    'status',
    RichText::create()
        ->add('Paid', bold: true, color: '008000')
        ->addLineBreak()
        ->add('on 1 May', italic: true, size: 9.5)
        ->addLineBreak()
        ->addLink('View invoice', 'https://example.com/invoices/1042'),
);
```

Links use the template's `Hyperlink` style if it has one; otherwise, format them yourself with `color` and `underline`.

### Images

```php
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Format\Length;

$document->setImage('logo', Image::fromFile('logo.png', width: Length::cm(4), description: 'Acme logo'));
```

`Image::fromBytes()` and `Image::fromBase64()` read an image from memory. Without a size, large images are made smaller to fit.

### Lists

```php
$document->insertBulletList('notes', ['Fragile', 'Keep dry']);
$document->insertNumberedList('steps', ['Unpack', 'Plug in']);
```

To build a list item by item, use `BulletList` or `NumberedList` with `insertList()`.

### Tables

```php
$document->insertTable('prices', [
    ['Coffee', '€ 4.50'],
    ['Apple pie', '€ 5.00'],
]);
```

Use `Table` and `Cell` to control the style, widths, row heights, alignment, borders, padding and spans:

```php
use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Length;

$table = Table::create(style: 'Invoice Table', columnWidths: [3, 1])
    ->addRow(['Item', Cell::create('Price', align: Align::Right)], header: true, height: Length::cm(1))
    ->addRow(['Coffee', Cell::create('€ 4.50', align: Align::Right)])
    ->addRow([Cell::create('Prices include tax', columnSpan: 2, background: 'EEEEEE')]);

$document->insertTable('prices', $table);
```

`style` is the name of a table style in the template.

### Several at once

Like `setMultipleText()`, these take the values by name and are faster than a call for each:

```php
$document->setMultipleImages(['logo' => $logo, 'signature' => $signature]);
$document->insertMultipleLists(['notes' => $bulletList, 'steps' => $numberedList]);
$document->insertMultipleTables(['prices' => $table, 'totals' => [['Total', '€ 9.50']]]);
```

### Blocks

A block is the content between two markers, including any tables. Each marker is alone in its own paragraph, apart from page breaks:

```text
${item}
${description}: ${price}
${/item}
```

```php
$document->keepBlock('item');      // keep the content, remove the markers
$document->removeBlock('item');    // remove the content and the markers
$document->cloneBlock('item', 3);  // repeat the content three times
```

To give every copy its own values, clone with `indexed: true`. The names in the first copy then end in `#1`, in the second in `#2`, and so on:

```php
$document
    ->cloneBlock('item', 2, indexed: true)
    ->setMultipleText([
        'description#1' => 'Coffee',
        'price#1' => '€ 4.50',
        'description#2' => 'Apple pie',
        'price#2' => '€ 5.00',
    ]);
```

### Custom delimiters

If `${name}` does not suit your templates, choose other delimiters, and another prefix for the closing marker of a block:

```php
// {{customer}}, and {{item}} ... {{end:item}} for a block
Template::open('letter.docx', openingDelimiter: '{{', closingDelimiter: '}}', closingBlockPrefix: 'end:');
```

### Without files

Use the bytes of a `.docx` file instead of a path, for example for a template in a database:

```php
$bytes = Template::fromBytes($template)
    ->setText('customer', 'Ada')
    ->toBytes();
```

### Names in the document

`placeholders()` and `blocks()` list the names that are still in the document, for example to check a template:

```php
Template::open('letter.docx')->placeholders(); // ['customer', 'order']
```

### Errors

Every exception implements `Jaggx\DocxProcessor\Exception\DocxProcessorException`.

## Limitations

- Lists have one level, and table cells cannot contain lists.
- A numbered list that is inserted before its block is cloned continues its numbers across the copies. Clone first.
- Text boxes are not resized. Turn on "Resize shape to fit text" in Word if the content varies.
- Files saved as "Strict Open XML Document" are not supported.

## Development

```bash
composer install
composer check    # everything below
composer cs       # PSR-12 check (composer cs:fix to fix)
composer stan     # PHPStan
composer test     # Pest
```

The tests also check the documents they produce against the WordprocessingML schemas, and open some of them in LibreOffice if it is installed.

## License

[MIT](LICENSE)
