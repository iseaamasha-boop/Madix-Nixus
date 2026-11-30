<?php
declare(strict_types=1);

namespace Tests;

/**
 * فحص أن شيفرة JavaScript بصيغة ES5 فقط (متصفحات أندرويد القديمة في صفحات الهوتسبوت):
 * تُحذف التعليقات والنصوص والتعابير النمطية أولاً، ثم يُبحث عن صيغ ES6+ وواجهات لا تعرفها تلك المتصفحات.
 */
final class Es5
{
    public const RULES = [
        '=>'               => '/=>/',
        'let'              => '/(?<![\w$.])let\s+[\w$\[{]/',
        'const'            => '/(?<![\w$.])const\s+[\w$\[{]/',
        'class'            => '/(?<![\w$.])class\s+[\w${]/',
        'async'            => '/(?<![\w$.])async\s+(function\b|\(|[\w$]+\s*=>)/',
        'await'            => '/(?<![\w$.])await\s/',
        'fetch('           => '/(?<![\w$.])fetch\s*\(/',
        'template literal' => '/`/',
        'spread'           => '/\.\.\./',
        'for…of'           => '/for\s*\(\s*(var\s+)?[\w$]+\s+of\s/',
        'import/export'    => '/(?<![\w$.])(import|export)\s+[\w${*]/',
        'Promise'          => '/(?<![\w$.])Promise\b/',
        '.includes('       => '/\.includes\s*\(/',
        '.startsWith('     => '/\.(startsWith|endsWith|padStart|padEnd|repeat)\s*\(/',
        'Object.assign'    => '/Object\.(assign|entries|values)\b/',
        'Array.from'       => '/Array\.(from|of)\b/',
        '.closest('        => '/\.closest\s*\(/',
        '.matches('        => '/\.matches\s*\(/',
        '.dataset'         => '/\.dataset\b/',
        'classList'        => '/\.classList\b/',
    ];

    /** الشيفرة بلا تعليقات ولا نصوص ولا تعابير نمطية */
    public static function strip(string $js): string
    {
        $out = '';
        $n = strlen($js);
        $i = 0;
        $prev = '';
        while ($i < $n) {
            $c = $js[$i];
            $d = $i + 1 < $n ? $js[$i + 1] : '';
            if ($c === '/' && $d === '/') {
                $j = strpos($js, "\n", $i);
                $i = $j === false ? $n : $j;
                continue;
            }
            if ($c === '/' && $d === '*') {
                $j = strpos($js, '*/', $i + 2);
                $i = $j === false ? $n : $j + 2;
                $out .= ' ';
                continue;
            }
            if ($c === '"' || $c === "'") {
                $j = $i + 1;
                while ($j < $n && $js[$j] !== $c && $js[$j] !== "\n") {
                    $j += $js[$j] === '\\' ? 2 : 1;
                }
                $out .= '""';
                $i = $j + 1;
                $prev = '"';
                continue;
            }
            if ($c === '`') {
                // تبقى العلامة ليكشفها الفحص، ويُتخطى محتواها
                $j = $i + 1;
                while ($j < $n && $js[$j] !== '`') {
                    $j += $js[$j] === '\\' ? 2 : 1;
                }
                $out .= '``';
                $i = $j + 1;
                $prev = '`';
                continue;
            }
            if ($c === '/' && ($prev === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $prev)
                || preg_match('/(?<![\w$])(return|typeof|case|in|of|delete|void|throw|new|instanceof)\s*$/', $out))) {
                $j = $i + 1;
                $cls = false;
                while ($j < $n && $js[$j] !== "\n") {
                    $ch = $js[$j];
                    if ($ch === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($ch === '[') {
                        $cls = true;
                    } elseif ($ch === ']') {
                        $cls = false;
                    } elseif ($ch === '/' && !$cls) {
                        break;
                    }
                    $j++;
                }
                $j++;
                while ($j < $n && ctype_alpha($js[$j])) {
                    $j++;
                }
                $out .= '/r/';
                $i = $j;
                $prev = 'r';
                continue;
            }
            $out .= $c;
            if (!ctype_space($c)) {
                $prev = $c;
            }
            $i++;
        }
        return $out;
    }

    /** أسماء الصيغ غير المسموحة الموجودة في الشيفرة */
    public static function problems(string $js): array
    {
        $code = self::strip($js);
        $found = [];
        foreach (self::RULES as $name => $re) {
            if (preg_match($re, $code)) {
                $found[] = $name;
            }
        }
        return $found;
    }

    /** نصوص <script> المضمّنة في صفحة HTML */
    public static function inlineScripts(string $html): array
    {
        preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is', $html, $m);
        return $m[1];
    }
}
