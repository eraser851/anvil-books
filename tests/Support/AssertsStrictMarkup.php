<?php

namespace Tests\Support;

use DOMDocument;
use DOMXPath;

/**
 * Assertions for the strict Content Security Policy: markup may carry no
 * inline script, style block, style attribute or event-handler attribute, and
 * may load nothing from another site.
 */
trait AssertsStrictMarkup
{
    protected function assertStrictMarkup(string $html, string $label = 'page'): void
    {
        $xpath = new DOMXPath($this->loadHtml($html));

        $this->assertSame(0, $xpath->query('//style')->length, "{$label}: has a <style> block");
        $this->assertSame(0, $xpath->query('//*[@style]')->length, "{$label}: has a style attribute");
        $this->assertSame(0, $xpath->query("//@*[starts-with(translate(name(), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), 'on')]")->length, "{$label}: has an on* handler attribute");
        $this->assertSame(0, $xpath->query('//script[not(@src)]')->length, "{$label}: has an inline <script>");

        foreach ($xpath->query('//script[@src]') as $script) {
            $this->assertSame('', trim($script->textContent), "{$label}: a script with src also has inline code");
        }

        foreach ($xpath->query('//@href | //@src | //@action | //@formaction | //@data | //@poster') as $attribute) {
            $value = strtolower(trim($attribute->value));

            $this->assertStringStartsNotWith('javascript:', $value, "{$label}: javascript: address");
            $this->assertDoesNotMatchRegularExpression('~^(https?:)?//(?!localhost(:\d+)?(/|$))~', $value, "{$label}: loads or points to another site: {$value}");
        }
    }

    /**
     * The attributes on the <html> element.
     *
     * @return array<string, string>
     */
    protected function htmlAttributes(string $html): array
    {
        $attributes = [];

        foreach ($this->loadHtml($html)->documentElement->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }

    protected function loadHtml(string $html): DOMDocument
    {
        $document = new DOMDocument;

        libxml_use_internal_errors(true);
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        return $document;
    }
}
