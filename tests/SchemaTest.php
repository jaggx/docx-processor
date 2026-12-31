<?php

declare(strict_types=1);

it('accepts valid markup and the attributes that Word adds', function (string $body): void {
    expect(schemaErrors(documentXml($body)))->toBe([]);
})->with([
    'paragraph' => paragraph('Text'),
    'table' => TABLE . '<w:p/>',
    'nested table' => str_replace('<w:p/>', TABLE . '<w:p/>', TABLE) . '<w:p/>',
    'text box' => '<w:p>' . textBox(paragraph('Text') . TABLE . '<w:p/>') . '</w:p>',
    'Word attributes' => '<w:p w14:paraId="0A" w14:textId="0B"/>',
]);

it('rejects markup that is not valid', function (string $body, string $error): void {
    expect(schemaErrors(documentXml($body)))->toHaveCount(1)
        ->and(schemaErrors(documentXml($body))[0])->toContain($error);
})->with([
    'wrong order' => ['<w:p><w:r><w:t>a</w:t><w:rPr/></w:r></w:p>', 'rPr'],
    'unknown attribute' => ['<w:p w:other="1"/>', 'other'],
    'unknown Word attribute' => ['<w:p w14:other="1"/>', 'other'],
    'text box with text outside a paragraph' => [
        '<w:p><w:r>' . oldTextBox('<w:r><w:t>a</w:t></w:r>') . '</w:r></w:p>',
        'not expected',
    ],
    'empty text box' => ['<w:p><w:r>' . oldTextBox('') . '</w:r></w:p>', 'text box'],
    'empty cell' => [str_replace('<w:p/>', '', TABLE) . '<w:p/>', 'cell'],
    'cell that ends with a table' => [str_replace('<w:p/>', TABLE, TABLE) . '<w:p/>', 'cell'],
]);
