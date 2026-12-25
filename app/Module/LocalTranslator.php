<?php

namespace App\Module;

/**
 * 后端文案翻译器（替代 doo.so 的 translate 能力）。
 *
 * 数据源是仓库自带的 public/language/api/key.json 与各语言 JSON 数组：
 * - key 与值按数组下标对齐；
 * - 键里的 (%T1)/(%M1) 是参数占位符，业务代码通常传入 (*) 或已经拼好的具体文案；
 * - (%T1) 原样保留，(%M1) 的参数会递归翻译。
 */
class LocalTranslator
{
    private const CONTEXT_KEY_RE = '/^\[[a-z][a-z0-9_]*]\.([\s\S]+)$/';
    private const SUPPORTED_LANGUAGES = ['en', 'ko', 'ja', 'de', 'fr', 'id', 'ru'];

    /** @var array<string, array|null> */
    private static array $loaded = [];

    public static function translate($text, ?string $lang = ''): string
    {
        $text = (string)$text;
        if ($text === '') {
            return '';
        }
        $language = self::normalizeLanguage($lang);
        if ($language === '') {
            return $text;
        }
        if ($language === 'zh') {
            return self::stripContextKey($text);
        }
        $bundle = self::load($language);
        if ($bundle === null) {
            return self::stripContextKey($text);
        }
        return self::translateText($text, $bundle, $language, 0);
    }

    private static function translateText(string $text, array $bundle, string $language, int $depth): string
    {
        $fallback = self::stripContextKey($text);
        $candidates = $fallback === $text ? [$text] : [$text, $fallback];
        foreach ($candidates as $candidate) {
            if (isset($bundle['exact'][$candidate])) {
                return $bundle['exact'][$candidate];
            }
            $hasPlaceholder = str_contains($candidate, '(*)') || str_contains($candidate, '(**)');
            if ($hasPlaceholder) {
                $normalized = self::normalizePlaceholders($candidate);
                if (isset($bundle['templates'][$normalized])) {
                    return self::renderTemplate($bundle['templates'][$normalized], null, $bundle, $language, $depth);
                }
                // 带占位符的模板没命中时，不再拿具体文案的正则去误匹配
                continue;
            }
            foreach ($bundle['patterns'] as $pattern) {
                if (preg_match($pattern['regex'], $candidate, $matches)) {
                    array_shift($matches);
                    return self::renderTemplate($pattern, array_values($matches), $bundle, $language, $depth);
                }
            }
        }
        return $fallback;
    }

    private static function renderTemplate(array $template, ?array $captures, array $bundle, string $language, int $depth): string
    {
        $rendered = preg_replace_callback('/\(%([TM])(\d+)\)/', function (array $match) use ($captures, $bundle, $language, $depth) {
            if ($captures === null) {
                return '(*)';
            }
            $value = (string)($captures[(int)$match[2] - 1] ?? '');
            if ($match[1] === 'M' && $value !== '' && $depth < 3) {
                return self::translateText($value, $bundle, $language, $depth + 1);
            }
            return $value;
        }, $template['value']);
        return $rendered ?? $template['value'];
    }

    private static function load(string $language): ?array
    {
        if (array_key_exists($language, self::$loaded)) {
            return self::$loaded[$language];
        }
        $dir = base_path('public/language/api');
        $keyFile = "{$dir}/key.json";
        $languageFile = "{$dir}/{$language}.json";
        if (!is_file($keyFile) || !is_file($languageFile)) {
            return self::$loaded[$language] = null;
        }
        $keys = json_decode((string)@file_get_contents($keyFile), true);
        $values = json_decode((string)@file_get_contents($languageFile), true);
        if (!is_array($keys) || !is_array($values)) {
            return self::$loaded[$language] = null;
        }
        $exact = [];
        $templates = [];
        $patterns = [];
        $count = min(count($keys), count($values));
        for ($i = 0; $i < $count; $i++) {
            $key = (string)$keys[$i];
            $value = (string)$values[$i];
            if ($value === '') {
                continue;
            }
            if (preg_match('/\(%[TM]\d+\)/', $key)) {
                $normalized = self::normalizePlaceholders($key);
                $staticParts = preg_split('/\(\*\)/', $normalized) ?: [''];
                $regex = implode('(.+?)', array_map(
                    static fn(string $part): string => preg_quote($part, '~'),
                    $staticParts
                ));
                $template = ['value' => $value, 'normalized' => $normalized];
                $templates[$normalized] = $template;
                $patterns[] = ['regex' => '~^' . $regex . '$~us', 'value' => $value];
            } else {
                $exact[$key] = $value;
            }
        }
        return self::$loaded[$language] = [
            'exact' => $exact,
            'templates' => $templates,
            'patterns' => $patterns,
        ];
    }

    private static function normalizePlaceholders(string $text): string
    {
        $text = preg_replace('/\(%[TM]\d+\)/', '(*)', $text) ?? $text;
        return str_replace('(**)', '(*)', $text);
    }

    private static function stripContextKey(string $text): string
    {
        return preg_match(self::CONTEXT_KEY_RE, $text, $matches) ? $matches[1] : $text;
    }

    private static function normalizeLanguage(?string $lang): string
    {
        $lang = strtolower(trim(str_replace('_', '-', (string)$lang)));
        if ($lang === '') {
            return '';
        }
        if (in_array($lang, ['zh', 'zh-cn', 'zh-hans', 'cn'], true)) {
            return 'zh';
        }
        if (in_array($lang, ['zh-cht', 'zh-tw', 'zh-hk', 'zh-hant', 'zh-tr'], true)) {
            return 'zh-CHT';
        }
        $base = explode('-', $lang, 2)[0];
        return in_array($base, self::SUPPORTED_LANGUAGES, true) ? $base : '';
    }
}
