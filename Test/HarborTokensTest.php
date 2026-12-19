<?php

require_once 'tests/units/Base.php';

use PHPUnit\Framework\TestCase;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = [
        '--border',
        '--card',
        '--card-foreground',
        '--destructive',
        '--muted',
        '--muted-foreground',
        '--primary',
        '--radius-lg',
        '--radius-md',
        '--ring',
        '--row-line',
        '--shadow-md',
        '--success',
        '--warning',
    ];

    /** Harbor's dark-stage overrides (kit-float.css): the glass over art reads them so text stays light on any image. */
    private const STAGE_TOKENS = [
        '--stage-dark-background',
        '--stage-dark-card',
        '--stage-dark-foreground',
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
                return in_array($first[1] ?? '', [...self::KIT_TOKENS, ...self::STAGE_TOKENS], true) ? 'var()' : $match[0];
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
        $floatPath = PLUGINS_DIR.'/Harbor/Assets/css/kit-float.css';
        if (is_readable($floatPath)) {
            $float = file_get_contents($floatPath);
            foreach (self::STAGE_TOKENS as $token) {
                $this->assertStringContainsString('var('.$token.',', $float);
            }
        }
    }

    public function testGlassDegrades(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/windowsill.css');
        // backdrop-filter only inside @supports, solid panels for reduced transparency, no motion when reduced.
        $outsideSupports = preg_replace('~@supports\s*\(backdrop-filter[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $css);
        $outsideSupports = preg_replace('~@media \(prefers-reduced-transparency: reduce\)\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $outsideSupports);
        $this->assertDoesNotMatchRegularExpression('~backdrop-filter:\s*blur~', $outsideSupports);
        $this->assertStringContainsString('@media (prefers-reduced-transparency: reduce)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $this->assertMatchesRegularExpression('~\.windowsill \[hidden\]\s*\{\s*display: none~', $css);

        // Review L11: a browser without backdrop-filter gets a solid panel over the art, not a see-through one.
        $this->assertSame(1, preg_match('~\n\.windowsill-has-art \.windowsill-glass \{([^}]*)\}~', $outsideSupports, $base));
        $this->assertMatchesRegularExpression('~background: var\(--stage-dark-card, #[0-9a-f]{6}\);~', $base[1]);
        $this->assertDoesNotMatchRegularExpression('~background:[^;]*transparent~', $base[1]);
    }
}
