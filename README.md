# docx-processor

[![Checks](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml/badge.svg?branch=main)](https://github.com/jaggx/docx-processor/actions/workflows/checks.yml)
[![Packagist](https://img.shields.io/packagist/v/jaggx/docx-processor)](https://packagist.org/packages/jaggx/docx-processor)
[![PHP](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fjaggx%2Fdocx-processor%2Fmain%2Fcomposer.json&query=%24.require.php&label=php&color=777bb4)](composer.json)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon.dist)
[![License](https://img.shields.io/github/license/jaggx/docx-processor)](LICENSE)

Create Word documents from templates in PHP by filling in placeholders.

Design the document in Word, write placeholders such as `${customer}` where the data should go, and fill them in from PHP. The layout and styling stay in the template, so you can change them without touching the code.

- **Text:** replace placeholders in the body, headers, footers and text boxes.
- **Rich text:** set different style options for each piece of a value, and add line, paragraph and page breaks.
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

Add breaks between the pieces:

```php
$document->setText(
    'terms',
    RichText::create()
        ->add('Terms', bold: true)
        ->addLineBreak()
        ->add('Payment within 14 days.')
        ->addParagraphBreak()
        ->add('Delivery within a week.')
        ->addPageBreak()
        ->add('Signature'),
);
```

| Method | Meaning |
| --- | --- |
| `addLineBreak()` | a new line in the same paragraph, like `"\n"` in the text (Shift+Enter in Word) |
| `addParagraphBreak()` | a new paragraph with the paragraph formatting of the placeholder (Enter in Word) |
| `addPageBreak()` | continues the same paragraph on the next page (Ctrl+Enter in Word) |

Text next to the placeholder stays next to the value. In a list, or in a paragraph that has a bullet or number, every new paragraph gets its own bullet or number.

Page breaks are meant for the text of the document. They are also accepted in table cells, headers and footers, but Word decides what to do with them there.

### Images

Put an image in place of a placeholder:

```php
use Jaggx\DocxProcessor\Image;
use Jaggx\DocxProcessor\Length;

$document->setImage('logo', Image::fromFile('logo.png', width: Length::cm(4), description: 'Acme logo'));
$document->setImage('code', Image::fromString($bytes));
$document->setImage('signature', Image::fromBase64($dataUri));
```

`fromBase64()` accepts plain base64 and data URIs such as `data:image/png;base64,…`. The format, which can be PNG, JPEG or GIF, is read from the content.

The image is placed in the line, like a character. To centre it or give it a line of its own, format the placeholder that way in Word.

| Option | Meaning |
| --- | --- |
| `width`, `height` | a `Length`; with only one of them, the other follows the proportions |
| `description` | the alternative text, for people who cannot see the image |

Without a width and height, an image has 96 pixels per inch and is made smaller if it does not fit on the page, in the table cell or in the text box.

Photos that a camera stored on their side are shown upright. An exact line spacing of the paragraph becomes a minimum, because Word would cut off the image.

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

### Tables

Put a table in place of a placeholder, with the rows in an array:

```php
$document->insertTable('prices', [
    ['Coffee', '€ 4.50'],
    ['Apple pie', '€ 5.00'],
]);
```

As with lists, text next to the placeholder gets its own paragraph. The table has thin borders, equal columns and the full width of the text.

Use `Table` and `Cell` for more control. Every option can be left out:

```php
use Jaggx\DocxProcessor\Align;
use Jaggx\DocxProcessor\Cell;
use Jaggx\DocxProcessor\Table;

$table = Table::create(style: 'Invoice Table', columnWidths: [3, 1])
    ->addRow(['Item', Cell::create('Price', align: Align::Right)], header: true)
    ->addRow(['Coffee', Cell::create('€ 4.50', align: Align::Right)])
    ->addRow([Cell::create('Prices include tax', columnSpan: 2, background: 'EEEEEE')]);

$document->insertTable('prices', $table);
```

A cell is a string, a `RichText` or a `Cell`. The text follows the paragraph style and formatting of the placeholder.

| Option of `Table::create()` | Meaning |
| --- | --- |
| `style` | the name of a table style in the template; if it is not there, the table gets the thin borders |
| `columnWidths` | the proportions of the columns: `[3, 1]` makes the first three times as wide |
| `width` | a `Length` or a `Percentage`, such as `Length::cm(12)` or `Percentage::create(50)` |
| `align` | the place of a table that does not fill the width |
| `borders`, `padding` | `Borders` and `Padding`, for the whole table |

| Option of `addRow()` | Meaning |
| --- | --- |
| `header` | repeats a row at the top of the table on every page, in the header look of the style |
| `splittable` | `false` keeps the row on one page |

| Option of `Cell::create()` | Meaning |
| --- | --- |
| `text` | an array makes a paragraph of each item |
| `columnSpan`, `rowSpan` | the number of columns and rows; the rows below leave out the cell, as in HTML |
| `align`, `verticalAlign` | `Align` and `VerticalAlign` |
| `background` | six hex digits |
| `borders`, `padding` | for this cell only |

Borders and padding are set for all sides at once or for each side. A side that you leave out does not change:

```php
use Jaggx\DocxProcessor\Border;
use Jaggx\DocxProcessor\Borders;
use Jaggx\DocxProcessor\BorderStyle;
use Jaggx\DocxProcessor\Length;
use Jaggx\DocxProcessor\Padding;

Table::create(
    borders: Borders::create(top: Border::create(BorderStyle::Double, width: 1.5, color: '008000')),
    padding: Padding::all(Length::mm(2)),
);

Table::create(borders: Borders::none());
```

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

### Text boxes

Everything above also works in text boxes and other shapes that contain text, without extra code. A few things to know when you design the template:

- The library does not change the size of a text box, so a long value can be cut off. Turn on "Resize shape to fit text" in Word for a text box with variable content.
- Both markers of a block must be in the same text box.
- Cloning a block also copies the text boxes in it. Position them relative to the paragraph, or the copies can end up on top of each other.
- Word attaches a floating text box to a paragraph. If that is the paragraph of a block marker, the block is not found: drag the anchor to another paragraph.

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

### Names in the document

`placeholders()` and `blocks()` list the names that are in the document at that moment, each once:

```php
$document = Template::open('letter.docx');

$document->placeholders();                               // ['customer', 'order']
$document->setText('customer', 'Ada')->placeholders();   // ['order']
$document->blocks();                                     // []
```

The names inside blocks are included. An unknown name is ignored by every other method, so this is also the way to check that a template has the names you expect.

### Errors

Every exception implements `DocxProcessorException`, in the namespace `Jaggx\DocxProcessor\Exception`:

| Exception | Thrown when |
| --- | --- |
| `InvalidTemplate` | the template is missing, unreadable or not a valid `.docx` file |
| `InvalidArgument` | an image cannot be read, or a colour, size, number of copies or table option is not possible |
| `CannotSaveDocument` | the output cannot be written |

## Limitations

- Lists have one level, and table cells cannot contain lists.
- Images cannot be added to lists, rich text or tables that are built in PHP.
- Both markers of a block must be in the same body, table cell, text box, header or footer, so a block cannot repeat table rows.
- Text in SmartArt, charts and old WordArt is not replaced.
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
