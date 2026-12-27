<?php
/**
 * Small YAML subset parser for front matter and menu files.
 *
 * Supports nested maps, lists, inline lists, quoted scalars with JSON-style
 * escapes, and literal/folded block scalars. It does not try to be a full YAML
 * implementation; it covers content front matter without extra dependencies.
 */

namespace GitSync;

if ( ! defined( 'ABSPATH' ) && ! defined( 'GITSYNC_CLI' ) ) {
    exit;
}

class GitSyncYamlParser {

    /**
     * @param string $text
     * @return array
     */
    public function parse( $text ) {
        $text = (string) $text;
        $text = preg_replace( '/^\xEF\xBB\xBF/', '', $text );
        $text = str_replace( array( "\r\n", "\r" ), "\n", $text );
        $lines = explode( "\n", $text );
        $index = 0;
        $value = $this->parseBlock( $lines, $index, 0 );
        return is_array( $value ) ? $value : array();
    }

    private function indentOf( $line ) {
        return strlen( $line ) - strlen( ltrim( $line, ' ' ) );
    }

    private function isIgnorable( $line ) {
        $trimmed = trim( $line );
        return '' === $trimmed || '#' === substr( $trimmed, 0, 1 );
    }

    private function nextMeaningful( $lines, $index ) {
        $count = count( $lines );
        $j     = $index;
        while ( $j < $count && $this->isIgnorable( $lines[ $j ] ) ) {
            $j++;
        }
        return $j < $count ? $j : null;
    }

    private function parseBlock( $lines, &$index, $indent ) {
        $j = $this->nextMeaningful( $lines, $index );
        if ( null === $j ) {
            return null;
        }
        $line = ltrim( $lines[ $j ], ' ' );
        if ( preg_match( '/^-(?:\s|$)/', $line ) ) {
            return $this->parseSequence( $lines, $index, $this->indentOf( $lines[ $j ] ) );
        }
        return $this->parseMapping( $lines, $index, $this->indentOf( $lines[ $j ] ) );
    }

    private function parseMapping( $lines, &$index, $indent ) {
        $result = array();
        $count  = count( $lines );

        while ( $index < $count ) {
            $line = $lines[ $index ];
            if ( $this->isIgnorable( $line ) ) {
                $index++;
                continue;
            }
            $currentIndent = $this->indentOf( $line );
            if ( $currentIndent < $indent ) {
                break;
            }
            if ( $currentIndent > $indent ) {
                $index++;
                continue;
            }
            $content = ltrim( $line, ' ' );
            if ( preg_match( '/^-(?:\s|$)/', $content ) ) {
                break;
            }

            $pair = $this->splitKeyValue( $content );
            if ( null === $pair ) {
                $index++;
                continue;
            }

            list( $key, $rest ) = $pair;
            $index++;
            $result[ $key ] = $this->parseValue( $rest, $lines, $index, $indent );
        }

        return $result;
    }

    private function parseSequence( $lines, &$index, $indent ) {
        $result = array();
        $count  = count( $lines );

        while ( $index < $count ) {
            $line = $lines[ $index ];
            if ( $this->isIgnorable( $line ) ) {
                $index++;
                continue;
            }
            $currentIndent = $this->indentOf( $line );
            if ( $currentIndent < $indent ) {
                break;
            }
            if ( $currentIndent > $indent ) {
                $index++;
                continue;
            }
            $content = ltrim( $line, ' ' );
            if ( ! preg_match( '/^-\s*(.*)$/', $content, $match ) ) {
                break;
            }

            $rest = $match[1];
            $index++;

            if ( '' === $rest ) {
                $j = $this->nextMeaningful( $lines, $index );
                if ( null !== $j && $this->indentOf( $lines[ $j ] ) > $indent ) {
                    $result[] = $this->parseBlock( $lines, $index, $this->indentOf( $lines[ $j ] ) );
                } else {
                    $result[] = '';
                }
                continue;
            }

            $pair = $this->splitKeyValue( $rest );
            if ( null !== $pair ) {
                list( $key, $value ) = $pair;
                $itemIndent = $indent + ( strpos( $content, $rest ) !== false ? strpos( $content, $rest ) : 2 );
                if ( $itemIndent <= $indent ) {
                    $itemIndent = $indent + 2;
                }
                $item = array();
                $item[ $key ] = $this->parseValue( $value, $lines, $index, $itemIndent );

                $j = $this->nextMeaningful( $lines, $index );
                if ( null !== $j && $this->indentOf( $lines[ $j ] ) > $indent ) {
                    $childIndent = $this->indentOf( $lines[ $j ] );
                    $more        = $this->parseMapping( $lines, $index, $childIndent );
                    if ( is_array( $more ) ) {
                        $item = array_merge( $item, $more );
                    }
                }
                $result[] = $item;
                continue;
            }

            $result[] = $this->parseScalar( $rest );
        }

        return $result;
    }

    private function parseValue( $rest, $lines, &$index, $ownerIndent ) {
        $rest = trim( $rest );

        if ( preg_match( '/^([|>])([+-]?)$/', $rest, $match ) ) {
            return $this->parseBlockScalar( $lines, $index, $ownerIndent, $match[1] );
        }

        if ( '' === $rest ) {
            $j = $this->nextMeaningful( $lines, $index );
            if ( null !== $j && $this->indentOf( $lines[ $j ] ) > $ownerIndent ) {
                return $this->parseBlock( $lines, $index, $this->indentOf( $lines[ $j ] ) );
            }
            return '';
        }

        return $this->parseScalar( $rest );
    }

    private function parseBlockScalar( $lines, &$index, $ownerIndent, $style ) {
        $count      = count( $lines );
        $collected  = array();
        $blockIndent = null;

        while ( $index < $count ) {
            $line = $lines[ $index ];
            if ( '' === trim( $line ) ) {
                $collected[] = '';
                $index++;
                continue;
            }
            $lineIndent = $this->indentOf( $line );
            if ( $lineIndent <= $ownerIndent ) {
                break;
            }
            if ( null === $blockIndent ) {
                $blockIndent = $lineIndent;
            }
            $collected[] = substr( $line, min( $blockIndent, strlen( $line ) ) );
            $index++;
        }

        while ( ! empty( $collected ) && '' === end( $collected ) ) {
            array_pop( $collected );
        }

        if ( '>' === $style ) {
            return implode( ' ', array_map( 'trim', $collected ) );
        }

        return implode( "\n", $collected );
    }

    private function splitKeyValue( $content ) {
        $length = strlen( $content );
        $quote  = '';
        for ( $i = 0; $i < $length; $i++ ) {
            $char = $content[ $i ];
            if ( '' !== $quote ) {
                if ( '\\' === $char && '"' === $quote && $i + 1 < $length ) {
                    $i++;
                    continue;
                }
                if ( $char === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( '"' === $char || "'" === $char ) {
                $quote = $char;
                continue;
            }
            if ( ':' === $char ) {
                $next = $i + 1 < $length ? $content[ $i + 1 ] : '';
                if ( '' === $next || ' ' === $next || "\t" === $next ) {
                    $key = trim( substr( $content, 0, $i ) );
                    $key = $this->parseScalar( $key );
                    return array( (string) $key, trim( substr( $content, $i + 1 ) ) );
                }
            }
        }
        return null;
    }

    private function parseScalar( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return '';
        }

        if ( '[' === $value[0] && substr( $value, -1 ) === ']' ) {
            return $this->parseInlineList( substr( $value, 1, -1 ) );
        }
        if ( '{' === $value[0] && substr( $value, -1 ) === '}' ) {
            return $this->parseInlineMap( substr( $value, 1, -1 ) );
        }

        if ( strlen( $value ) >= 2 && '"' === $value[0] && '"' === substr( $value, -1 ) ) {
            $decoded = json_decode( $value, true );
            if ( null !== $decoded || 'null' === trim( $value ) ) {
                return is_string( $decoded ) ? $decoded : $value;
            }
            return stripcslashes( substr( $value, 1, -1 ) );
        }

        if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === substr( $value, -1 ) ) {
            return str_replace( "''", "'", substr( $value, 1, -1 ) );
        }

        return $value;
    }

    private function splitInline( $value ) {
        $items   = array();
        $current = '';
        $quote   = '';
        $depth   = 0;
        $length  = strlen( $value );
        for ( $i = 0; $i < $length; $i++ ) {
            $char = $value[ $i ];
            if ( '' !== $quote ) {
                $current .= $char;
                if ( '\\' === $char && '"' === $quote && $i + 1 < $length ) {
                    $current .= $value[ ++$i ];
                    continue;
                }
                if ( $char === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( '"' === $char || "'" === $char ) {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if ( '[' === $char || '{' === $char ) {
                $depth++;
                $current .= $char;
                continue;
            }
            if ( ']' === $char || '}' === $char ) {
                $depth--;
                $current .= $char;
                continue;
            }
            if ( ',' === $char && 0 === $depth ) {
                $items[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if ( '' !== trim( $current ) || ! empty( $items ) ) {
            $items[] = $current;
        }
        return array_map( 'trim', $items );
    }

    private function parseInlineList( $value ) {
        $result = array();
        foreach ( $this->splitInline( $value ) as $item ) {
            if ( '' === $item ) {
                continue;
            }
            $result[] = $this->parseScalar( $item );
        }
        return $result;
    }

    private function parseInlineMap( $value ) {
        $result = array();
        foreach ( $this->splitInline( $value ) as $item ) {
            $pair = $this->splitKeyValue( $item );
            if ( null !== $pair ) {
                $result[ (string) $pair[0] ] = $this->parseScalar( $pair[1] );
            }
        }
        return $result;
    }
}
