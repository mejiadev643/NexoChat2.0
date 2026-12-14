<?php

namespace Tests\Unit;

use App\Support\LinkPreviewFetcher;
use PHPUnit\Framework\TestCase;

class LinkPreviewUrlTest extends TestCase
{
    public function test_extracts_first_http_or_https_link_and_trims_trailing_punctuation(): void
    {
        $this->assertSame(
            'https://example.test/a?b=1',
            LinkPreviewFetcher::extractFirstUrl('Mira https://example.test/a?b=1. y luego http://otro.test/x')
        );
        $this->assertSame(
            'http://example.test/news',
            LinkPreviewFetcher::extractFirstUrl('(ver http://example.test/news)')
        );
        $this->assertSame(
            'https://example.test/ruta',
            LinkPreviewFetcher::extractFirstUrl('Enlace: https://example.test/ruta, y más texto')
        );
        $this->assertNull(LinkPreviewFetcher::extractFirstUrl('Sin enlaces www.example.test o ftp://example.test'));
        $this->assertNull(LinkPreviewFetcher::extractFirstUrl(''));
    }

    public function test_ignores_links_longer_than_2048_characters(): void
    {
        $tooLong = 'https://example.test/'.str_repeat('a', 2048);
        $this->assertNull(LinkPreviewFetcher::extractFirstUrl($tooLong));

        $valid = 'https://example.test/'.str_repeat('a', 2000);
        $this->assertSame($valid, LinkPreviewFetcher::extractFirstUrl('Texto '.$valid.' fin'));
    }
}
