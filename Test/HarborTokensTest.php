<?php

require_once 'tests/units/Base.php';

use PHPUnit\Framework\TestCase;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = [
        '--border',
        '--card',
        '--card-foreground',
        '--muted-foreground',
        '--primary',
        '--radius-lg',
        '--radius-md',
        '--row-line',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/windowsill.css');
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~i', $css);

        // Match each outer var() with its nested fallbacks before checking the first token.
        $outsideKitFallbacks = preg_replace_callback(
            '~\bvar\((?<body>(?:[^()]++|\((?&body)\))*)\)~i',
            static function (array $match): string {
                preg_match('~^\s*(--[\w-]+)\s*,~', $match['body'], $first);
                return in_array($first[1] ?? '', self::KIT_TOKENS, true) ? 'var()' : $match[0];
            },
            $css
        );
        $this->assertDoesNotMatchRegularExpression(
            '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i',
            $outsideKitFallbacks,
            'windowsill.css'
        );

        $tokensPath = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensPath)) {
            $tokens = file_get_contents($tokensPath);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\s*'.preg_quote($token, '~').'\s*:~m', $tokens);
            }
        }
    }
}
