<?php
/**
 * Markdown Parser Class
 * Parses Markdown files and extracts content and metadata.
 */

namespace GitSync;

use WP_Error;
use function __;
use function sanitize_title;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GitSyncMarkdownParser {

    /** @var GitSyncYamlParser */
    private $yaml;

    public function __construct( $yaml = null ) {
        $this->yaml = $yaml ? $yaml : new GitSyncYamlParser();
    }

    /**
     * Parse markdown file.
     */
    public function parseFile( $file_path ) {
        if ( ! file_exists( $file_path ) ) {
            return new WP_Error( 'file_not_found', __( 'Markdown file not found.', 'gitsync' ) );
        }

        $content = file_get_contents( $file_path );
        if ( false === $content ) {
            return new WP_Error( 'read_error', __( 'Failed to read markdown file.', 'gitsync' ) );
        }

        return $this->parseContent( $content, $file_path );
    }

    /**
     * Parse markdown content.
     */
    public function parseContent( $content, $file_path = '' ) {
        $content = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $content );
        $content = str_replace( array( "\r\n", "\r" ), "\n", $content );

        $data = array(
            'metadata'     => array(),
            'content'      => '',
            'file_path'    => $file_path,
        );

        if ( preg_match( '/^---\s*\n(.*?)\n---\s*(?:\n|$)(.*)$/s', $content, $matches ) ) {
            $parsed_metadata = $this->yaml->parse( $matches[1] );
            $data['metadata'] = is_array( $parsed_metadata ) ? $parsed_metadata : array();
            $data['content']  = trim( $matches[2] );
        } else {
            $data['content'] = trim( $content );
            if ( preg_match( '/^#\s+(.+)$/m', $data['content'], $title_match ) ) {
                $data['metadata']['title'] = trim( $title_match[1] );
            }
        }

        $data['html_content'] = $this->markdownToHtml( $data['content'] );
        $data['content_type'] = $this->determineContentType( $data['metadata'], $file_path );

        return $data;
    }

    /**
     * Convert markdown to HTML.
     */
    public function markdownToHtml( $markdown ) {
        $markdown = str_replace( array( "\r\n", "\r" ), "\n", (string) $markdown );
        $lines    = explode( "\n", $markdown );
        $output   = array();
        $paragraph = array();
        $list_type = '';
        $in_fence  = false;
        $fence     = array();

        $flush_paragraph = function () use ( &$paragraph, &$output ) {
            if ( empty( $paragraph ) ) {
                return;
            }
            $text = implode( ' ', array_map( 'trim', $paragraph ) );
            if ( '' !== $text ) {
                $output[] = '<p>' . $this->inline( $text ) . '</p>';
            }
            $paragraph = array();
        };

        $close_list = function () use ( &$list_type, &$output ) {
            if ( '' !== $list_type ) {
                $output[] = '</' . $list_type . '>';
                $list_type = '';
            }
        };

        foreach ( $lines as $line ) {
            if ( $in_fence ) {
                if ( preg_match( '/^\s*```/', $line ) ) {
                    $output[] = '<pre><code>' . htmlspecialchars( implode( "\n", $fence ), ENT_QUOTES, 'UTF-8' ) . '</code></pre>';
                    $fence    = array();
                    $in_fence = false;
                } else {
                    $fence[] = $line;
                }
                continue;
            }

            if ( preg_match( '/^\s*```/', $line ) ) {
                $flush_paragraph();
                $close_list();
                $in_fence = true;
                continue;
            }

            if ( '' === trim( $line ) ) {
                $flush_paragraph();
                $close_list();
                continue;
            }

            if ( preg_match( '/^\s*(\*\s*){3,}$|^\s*(-\s*){3,}$|^\s*(_\s*){3,}$/', $line ) ) {
                $flush_paragraph();
                $close_list();
                $output[] = '<hr />';
                continue;
            }

            if ( preg_match( '/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $match ) ) {
                $flush_paragraph();
                $close_list();
                $level    = strlen( $match[1] );
                $output[] = '<h' . $level . '>' . $this->inline( trim( $match[2] ) ) . '</h' . $level . '>';
                continue;
            }

            if ( preg_match( '/^\s*>\s?(.*)$/', $line, $match ) ) {
                $flush_paragraph();
                $close_list();
                $output[] = '<blockquote><p>' . $this->inline( trim( $match[1] ) ) . '</p></blockquote>';
                continue;
            }

            if ( preg_match( '/^\s*[-*+]\s+(.+)$/', $line, $match ) ) {
                $flush_paragraph();
                if ( 'ul' !== $list_type ) {
                    $close_list();
                    $output[]  = '<ul>';
                    $list_type = 'ul';
                }
                $output[] = '<li>' . $this->inline( trim( $match[1] ) ) . '</li>';
                continue;
            }

            if ( preg_match( '/^\s*\d+[.)]\s+(.+)$/', $line, $match ) ) {
                $flush_paragraph();
                if ( 'ol' !== $list_type ) {
                    $close_list();
                    $output[]  = '<ol>';
                    $list_type = 'ol';
                }
                $output[] = '<li>' . $this->inline( trim( $match[1] ) ) . '</li>';
                continue;
            }

            if ( preg_match( '/^\s*</', $line ) ) {
                $flush_paragraph();
                $close_list();
                $output[] = $line;
                continue;
            }

            $close_list_if_any = $list_type;
            if ( '' !== $close_list_if_any ) {
                $close_list();
            }
            $paragraph[] = $line;
        }

        if ( $in_fence ) {
            $output[] = '<pre><code>' . htmlspecialchars( implode( "\n", $fence ), ENT_QUOTES, 'UTF-8' ) . '</code></pre>';
        }
        $flush_paragraph();
        $close_list();

        return implode( "\n", $output );
    }

    private function inline( $text ) {
        $placeholders = array();
        $store = function ( $value ) use ( &$placeholders ) {
            $key = "\x1A" . count( $placeholders ) . "\x1A";
            $placeholders[ $key ] = $value;
            return $key;
        };

        $text = preg_replace_callback( '/`([^`]+)`/', function ( $match ) use ( $store ) {
            return $store( '<code>' . htmlspecialchars( $match[1], ENT_QUOTES, 'UTF-8' ) . '</code>' );
        }, $text );

        $text = preg_replace_callback( '/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', function ( $match ) use ( $store ) {
            return $store( '<img src="' . $match[2] . '" alt="' . $match[1] . '" />' );
        }, $text );

        $text = preg_replace_callback( '/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', function ( $match ) use ( $store ) {
            return $store( '<a href="' . $match[2] . '">' . $match[1] . '</a>' );
        }, $text );

        $text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
        $text = preg_replace( '/(?<!\w)__(.+?)__(?!\w)/', '<strong>$1</strong>', $text );
        $text = preg_replace( '/(?<![\w*])\*([^*]+)\*(?![\w*])/', '<em>$1</em>', $text );
        $text = preg_replace( '/(?<!\w)_([^_]+)_(?!\w)/', '<em>$1</em>', $text );

        foreach ( $placeholders as $key => $value ) {
            $text = str_replace( $key, $value, $text );
        }

        return $text;
    }

    /**
     * Determine content type from metadata or file path.
     */
    private function determineContentType( $metadata, $file_path ) {
        if ( ! empty( $metadata['content_type'] ) ) {
            $candidate = strtolower( (string) $metadata['content_type'] );
            if ( in_array( $candidate, array( 'post', 'page', 'product', 'menu' ), true ) ) {
                return $candidate;
            }
        }

        $path = str_replace( '\\', '/', strtolower( (string) $file_path ) );
        $segments = array_values( array_filter( explode( '/', trim( $path, '/' ) ) ) );

        foreach ( $segments as $segment ) {
            if ( in_array( $segment, array( 'page', 'pages' ), true ) ) {
                return 'page';
            }
            if ( in_array( $segment, array( 'product', 'products' ), true ) ) {
                return 'product';
            }
            if ( in_array( $segment, array( 'menu', 'menus' ), true ) ) {
                return 'menu';
            }
            if ( in_array( $segment, array( 'post', 'posts', 'blog' ), true ) ) {
                return 'post';
            }
        }

        if ( isset( $metadata['type'] ) && in_array( strtolower( (string) $metadata['type'] ), array( 'post', 'page', 'product' ), true ) ) {
            return strtolower( (string) $metadata['type'] );
        }

        return 'post';
    }

    /**
     * Extract slug from metadata or file path.
     *
     * Directory layouts use "<date>-<slug>/index.md"; the date prefix is removed
     * so the directory name is the slug. Flat files use the file basename.
     */
    public function extractSlug( $data ) {
        if ( isset( $data['metadata']['slug'] ) && '' !== trim( (string) $data['metadata']['slug'] ) ) {
            return sanitize_title( (string) $data['metadata']['slug'] );
        }

        $file_path = isset( $data['file_path'] ) ? str_replace( '\\', '/', (string) $data['file_path'] ) : '';
        $basename  = basename( $file_path );

        if ( in_array( strtolower( $basename ), array( 'index.md', 'index.markdown' ), true ) ) {
            $dir  = basename( dirname( $file_path ) );
            $slug = preg_replace( '/^\d{4}-\d{2}-\d{2}-/', '', $dir );
            return sanitize_title( $slug );
        }

        $basename = preg_replace( '/\.(md|markdown)$/i', '', $basename );
        $basename = preg_replace( '/^\d{4}-\d{2}-\d{2}-/', '', $basename );
        return sanitize_title( $basename );
    }

    /**
     * Extract date from metadata or a date-prefixed directory/file name.
     */
    public function extractDate( $data ) {
        if ( ! empty( $data['metadata']['date'] ) ) {
            $date = trim( (string) $data['metadata']['date'] );
            if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $date, $match ) ) {
                return $match[1];
            }
        }

        $file_path = isset( $data['file_path'] ) ? str_replace( '\\', '/', (string) $data['file_path'] ) : '';
        if ( preg_match( '#/(\d{4}-\d{2}-\d{2})-#', $file_path, $match ) ) {
            return $match[1];
        }
        if ( preg_match( '#(\d{4}-\d{2}-\d{2})-#', basename( $file_path ), $match ) ) {
            return $match[1];
        }
        return '';
    }

    /**
     * Slug derived from the title, used as a fallback when matching pages.
     */
    public function titleSlug( $data ) {
        if ( ! empty( $data['metadata']['title'] ) ) {
            return sanitize_title( (string) $data['metadata']['title'] );
        }
        if ( ! empty( $data['metadata']['name'] ) ) {
            return sanitize_title( (string) $data['metadata']['name'] );
        }
        return '';
    }
}
