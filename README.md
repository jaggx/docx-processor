# docx-processor

[![Checks](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml/badge.svg?branch=main)](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml)
[![Packagist](https://img.shields.io/packagist/v/jaggx/docx-processor)](https://packagist.org/packages/jaggx/docx-processor)
[![PHP](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fjaggx%2Fdocx-processor%2Fmain%2Fcomposer.json&query=%24.require.php&label=php&color=777bb4)](composer.json)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon.dist)
[![License](https://img.shields.io/github/license/jaggx/docx-processor)](LICENSE)

Create Word documents from templates in PHP by filling in placeholders.

Design the document in Word, write placeholders such as `${customer}` where the data should go, and fill them in from PHP. The layout and styling stay in the template, so you can change them without touching the code.

- **Text:** replace placeholders in the body, headers and footers.
- **Rich text:** set different style options for each piece of a value.
- **Lists:** put a bullet or numbered list in place of a placeholder.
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

### Text

`setText()` replaces every occurrence of a placeholder. In the value, `"\n"` becomes a line break and `"\t"` a tab:

```php
$document->setText('address', "1 Main Street\nLondon");
```

`setMultipleText()` fills several placeholders at once, which is faster than a call for each:

```php
$document->setMultipleText([
    'customer' => 'Ada',
    'order' => '1042',
]);
```

A placeholder inside one of these values is not filled by the same call.

Names can contain letters, digits, `_`, `.` and `-`.

### Rich text

Use `RichText` to format the pieces of a value:

```php
use Jaggx\DocxProcessor\RichText;

$document->setText(
    'status',
    RichText::create()
        ->add('Paid', bold: true, color: '008000')
        ->add(' on 1 May', italic: true, size: 9.5),
);
```

`setMultipleText()` accepts `RichText` values too.

The options are `bold`, `italic`, `underline`, `color` (six hex digits) and `size` (in points). Anything you leave out follows the placeholder, and `false` turns bold, italic or underline off.

### Bullet and numbered lists

Put a list in place of a placeholder:

```php
$document->insertBulletList('notes', ['Fragile', 'Keep dry']);
$document->insertNumberedList('steps', ['Unpack', 'Plug in']);
```

Text next to the placeholder gets its own paragraph. `Items: ${notes} as agreed.` becomes:

```text
Items:
  • Fragile
  • Keep dry
as agreed.
```

You can also build a list item by item, and use `RichText` for any item:

```php
use Jaggx\DocxProcessor\BulletList;

$list = BulletList::create()
    ->addItem('Keep dry')
    ->addItem(RichText::create()->add('Fragile', bold: true));

$document->insertList('notes', $list);
```

`NumberedList` works the same way. The items and their bullets or numbers follow the formatting of the placeholder.

Every numbered list starts at 1. If the list is inside a block, clone the block first and then insert the list. Otherwise the numbers continue across the copies.

### Blocks

A block is the content between two markers, each alone in its own paragraph:

```text
${discount}
You get 10% off this order.
${/discount}
```

```php
$document->keepBlock('discount');      // keep the content, remove the markers
$document->removeBlock('discount');    // remove the content and the markers
$document->cloneBlock('discount', 3);  // repeat the content three times
```

### Lists of data

To give every copy of a block its own values, clone it with `indexed: true`. The names in the first copy then end in `#1`, in the second in `#2`, and so on.

```text
${item}
${description}: ${price}
${/item}
```

```php
$items = [
    ['description' => 'Coffee', 'price' => '€ 4.50'],
    ['description' => 'Apple pie', 'price' => '€ 5.00'],
];

$document->cloneBlock('item', count($items), indexed: true);

$values = [];

foreach ($items as $index => $item) {
    $number = $index + 1;
    $values["description#$number"] = $item['description'];
    $values["price#$number"] = $item['price'];
}

$document->setMultipleText($values);
```

The result:

```text
Coffee: € 4.50
Apple pie: € 5.00
```

Blocks can be nested. The names of inner blocks are indexed too, so a block `phone` inside the first copy of `person` becomes `phone#1`.

### Errors

Every exception implements `DocxProcessorException`, in the namespace `Jaggx\DocxProcessor\Exception`:

| Exception | Thrown when |
| --- | --- |
| `InvalidTemplate` | the template is missing, unreadable or not a valid `.docx` file |
| `InvalidArgument` | a colour, size or number of copies is not possible |
| `CannotSaveDocument` | the output cannot be written |

## Limitations

- Lists have one level.
- Both markers of a block must be in the same body, table cell, header or footer, so a block cannot repeat table rows.
- Files saved as "Strict Open XML Document" are not supported. Save them as a normal Word document (`.docx`) first.

## Development

```bash
composer install
composer check    # everything below
composer cs       # PSR-12 check (composer cs:fix to fix)
composer stan     # PHPStan
composer test     # Pest
```

The tests also check the documents they produce against the WordprocessingML schemas.

## License

[MIT](LICENSE)
