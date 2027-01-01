<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Template;

it('returns an unchanged template as it was', function (): void {
    $bytes = bytesOf(fixture('minimal.docx'));

    expect(Template::fromBytes($bytes)->toBytes())->toBe($bytes);
});

it('makes the same document from bytes as from a file', function (): void {
    $fill = static fn (Template $document): Template => $document
        ->setText('text', 'X')
        ->insertBulletList('list', ['1']);
    $template = docxWithBody('<w:p><w:r><w:t>${text}${list}</w:t></w:r></w:p>');
    $expected = save($fill(Template::open($template)), $template);
    $document = $fill(Template::fromBytes(bytesOf($template)));

    foreach ([asFile($document->toBytes()), save($document, $template)] as $output) {
        foreach (['word/document.xml', 'word/numbering.xml', '[Content_Types].xml'] as $part) {
            expect(readPart($output, $part))->toBe(readPart($expected, $part));
        }
    }
});

it('can be edited further after returning the bytes', function (): void {
    $template = docxWithBody('<w:p><w:r><w:t>${a} ${b}</w:t></w:r></w:p>');
    $document = Template::fromBytes(bytesOf($template))->setText('a', '1');
    $first = $document->toBytes();
    $second = $document->setImage('b', Image::fromBytes(png()))->toBytes();

    expect(readPart(asFile($first)))->toContain('1 ${b}')
        ->and(readPart(asFile($second)))->toContain('<w:drawing>')
        ->and(readPart(asFile($second)))->not->toContain('${b}');
});

it('accepts other delimiters', function (): void {
    $template = docxWithBody('<w:p><w:r><w:t>{{a}}</w:t></w:r></w:p>');

    expect(Template::fromBytes(bytesOf($template), '{{', '}}')->placeholders())->toBe(['a']);
});

it('rejects impossible delimiters', function (): void {
    Template::fromBytes(bytesOf(fixture('minimal.docx')), 'a');
})->throws(InvalidArgument::class);

it('rejects bytes that are not a docx', function (string $bytes): void {
    expect(static fn (): Template => Template::fromBytes($bytes))
        ->toThrow(InvalidTemplate::class, 'The template is not a .docx file.');
})->with(['empty' => '', 'text' => 'hello']);

it('removes its temporary files', function (): void {
    $process = proc_open([PHP_BINARY, '-d', 'sys_temp_dir=' . ($directory = temporaryDirectory()), '-r', <<<'PHP'
        require $argv[1];
        $document = Jaggx\DocxProcessor\Template::fromBytes(file_get_contents($argv[2]))->setText('text', 'X');
        $document->toBytes();
        $files = glob(sys_get_temp_dir() . '/*');
        echo count($files), ' ', decoct(fileperms($files[0]) & 0777), ' ';
        unset($document);
        echo count(glob(sys_get_temp_dir() . '/*'));
        PHP, dirname(__DIR__) . '/vendor/autoload.php', fixture('minimal.docx')], [1 => ['pipe', 'w']], $pipes);

    expect(stream_get_contents($pipes[1]))->toBe('1 600 0')
        ->and(scandir($directory))->toBe(['.', '..']);
})->skipOnWindows();
