<?php

use GitSync\GitSyncYamlParser;
use PHPUnit\Framework\TestCase;

class YamlParserTest extends TestCase {
    private $parser;

    protected function setUp(): void {
        $this->parser = new GitSyncYamlParser();
    }

    public function test_quoted_scalars_keep_commas_colons_and_escapes() {
        $yaml = "title: \"Hello: World\"\nshort_description: \"A comma, a \\\"quote\\\" and a \\\\n newline\"\n";
        $parsed = $this->parser->parse( $yaml );

        $this->assertSame( 'Hello: World', $parsed['title'] );
        $this->assertSame( "A comma, a \"quote\" and a \\n newline", $parsed['short_description'] );
    }

    public function test_inline_and_block_structures() {
        $yaml = "categories: [art, prints]\nitems:\n  - title: Home\n    page: shop\n  - title: About\n    children:\n      - title: Child\n        url: /child\nattributes:\n  Size: \"Small, Large\"\n";
        $parsed = $this->parser->parse( $yaml );

        $this->assertSame( array( 'art', 'prints' ), $parsed['categories'] );
        $this->assertSame( 'Home', $parsed['items'][0]['title'] );
        $this->assertSame( 'shop', $parsed['items'][0]['page'] );
        $this->assertSame( 'Child', $parsed['items'][1]['children'][0]['title'] );
        $this->assertSame( 'Small, Large', $parsed['attributes']['Size'] );
    }

    public function test_block_scalar_preserves_lines() {
        $yaml = "description: |\n  line one\n  line two\n\nnext: value\n";
        $parsed = $this->parser->parse( $yaml );

        $this->assertSame( "line one\nline two", $parsed['description'] );
        $this->assertSame( 'value', $parsed['next'] );
    }
}
