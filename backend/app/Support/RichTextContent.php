<?php

namespace App\Support;

class RichTextContent
{
    public static function hasContent(string $value): bool
    {
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\p{Z}\s]+/u', '', $text);

        return is_string($text) && $text !== '';
    }
}
