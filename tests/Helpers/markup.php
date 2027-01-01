<?php

declare(strict_types=1);

const TABLE = '<w:tbl><w:tblPr/><w:tblGrid/><w:tr><w:tc><w:p/></w:tc></w:tr></w:tbl>';
const RED_RUN = '<w:r><w:rPr><w:color w:val="FF0000"/></w:rPr><w:t xml:space="preserve">X</w:t></w:r>';
const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
const COMPATIBILITY = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
const BULLETS = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';
const SECTION = '<w:sectPr><w:pgSz w:w="6000" w:h="5000"/>'
    . '<w:pgMar w:top="-500" w:right="400" w:bottom="500" w:left="500" w:header="0" w:footer="0" w:gutter="100"/>';

function documentXml(string $body): string
{
    return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        . 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
        . 'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" mc:Ignorable="w14">'
        . '<w:body>' . $body . '</w:body></w:document>';
}

function paragraph(string $text): string
{
    return '<w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p>';
}

/**
 * Creates a run with a text box as Word writes it: a shape, and a copy for programs that only know older shapes.
 */
function textBox(
    string $content,
    string $bodyProperties = '<wps:bodyPr/>',
    string $textBoxAttributes = '',
    string $style = 'width:200pt;height:100pt',
): string {
    return '<w:r><mc:AlternateContent><mc:Choice '
        . 'xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" Requires="wps">'
        . '<w:drawing><wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
        . '<wp:extent cx="2540000" cy="1270000"/><wp:docPr id="1" name="Text Box 1"/>'
        . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
        . '<a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">'
        . '<wps:wsp><wps:cNvSpPr txBox="1"/><wps:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="2540000" cy="1270000"/>'
        . '</a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></wps:spPr><wps:txbx><w:txbxContent>' . $content
        . '</w:txbxContent></wps:txbx>' . $bodyProperties . '</wps:wsp></a:graphicData></a:graphic></wp:inline>'
        . '</w:drawing></mc:Choice><mc:Fallback>' . oldTextBox($content, $style, $textBoxAttributes)
        . '</mc:Fallback></mc:AlternateContent></w:r>';
}

/**
 * Creates the w:pict of a text box as Word wrote it before 2010.
 */
function oldTextBox(string $content, string $style = '', string $attributes = ''): string
{
    return '<w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml" style="' . $style . '"><v:textbox' . $attributes
        . '><w:txbxContent>' . $content . '</w:txbxContent></v:textbox></v:shape></w:pict>';
}
