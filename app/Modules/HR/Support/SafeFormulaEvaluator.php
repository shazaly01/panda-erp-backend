<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use Exception;

/**
 * محلل معادلات رياضية وشرطية آمن (بدون eval) لقواعد الرواتب:
 * يدعم العمليات الحسابية (+ - * / ()) والمقارنات (> < >= <= == !=)
 * والدوال الآمنة: IF(cond, a, b), MAX(...), MIN(...), ROUND(val, decimals), ABS(val)
 */
class SafeFormulaEvaluator
{
    /** @var array<int, array{type: string, value: string}> */
    private array $tokens = [];
    private int $pos = 0;

    /**
     * تقييم معادلة رياضية/شرطية مقابل سياق المتغيرات الرقمية
     *
     * @param  array<string, mixed>  $context
     */
    public function evaluate(string $formula, array $context, string $ruleCode = ''): float
    {
        $numericContext = [];
        foreach ($context as $code => $value) {
            if (is_bool($value)) {
                $numericContext[strtoupper((string) $code)] = $value ? 1.0 : 0.0;
            } elseif (is_int($value) || is_float($value) || is_numeric($value)) {
                $numericContext[strtoupper((string) $code)] = (float) $value;
            }
        }

        $this->tokens = $this->tokenize($formula, $ruleCode);
        $this->pos = 0;

        if (empty($this->tokens)) {
            return 0.0;
        }

        $result = $this->parseComparison($numericContext, $ruleCode);

        if ($this->pos < count($this->tokens)) {
            $unexpected = $this->tokens[$this->pos]['value'];
            throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): رمز غير متوقع [{$unexpected}] في [{$formula}]");
        }

        return is_finite($result) ? $result : 0.0;
    }

    /**
     * تفكيك النص إلى وحدات (Tokens) مع التحقق الصارم من الرموز المسموحة
     *
     * @return array<int, array{type: string, value: string}>
     */
    private function tokenize(string $formula, string $ruleCode): array
    {
        $tokens = [];
        $len = strlen($formula);
        $i = 0;

        while ($i < $len) {
            $ch = $formula[$i];

            if (ctype_space($ch)) {
                $i++;
                continue;
            }

            // الأرقام (صحيحة أو عشرية)
            if (ctype_digit($ch) || ($ch === '.' && $i + 1 < $len && ctype_digit($formula[$i + 1]))) {
                $start = $i;
                $hasDot = false;
                while ($i < $len && (ctype_digit($formula[$i]) || ($formula[$i] === '.' && !$hasDot))) {
                    if ($formula[$i] === '.') {
                        $hasDot = true;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'NUMBER', 'value' => substr($formula, $start, $i - $start)];
                continue;
            }

            // المعرفات (أسماء المتغيرات أو الدوال مثل BASIC, MAX, IF)
            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                while ($i < $len && (ctype_alnum($formula[$i]) || $formula[$i] === '_')) {
                    $i++;
                }
                $tokens[] = ['type' => 'IDENT', 'value' => strtoupper(substr($formula, $start, $i - $start))];
                continue;
            }

            // معاملات المقارنة المركبة (>=, <=, ==, !=)
            $two = ($i + 1 < $len) ? $ch . $formula[$i + 1] : '';
            if (in_array($two, ['>=', '<=', '==', '!='], true)) {
                $tokens[] = ['type' => 'OP', 'value' => $two];
                $i += 2;
                continue;
            }

            // معاملات المقارنة والعمليات الفردية والأقواس والفاصلة
            if (in_array($ch, ['+', '-', '*', '/', '>', '<', '(', ')', ','], true)) {
                $type = match ($ch) {
                    '(' => 'LPAREN',
                    ')' => 'RPAREN',
                    ',' => 'COMMA',
                    default => 'OP',
                };
                $tokens[] = ['type' => $type, 'value' => $ch];
                $i++;
                continue;
            }

            throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): تحتوي على رمز غير مسموح [{$ch}] في [{$formula}]");
        }

        return $tokens;
    }

    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function consume(): array
    {
        return $this->tokens[$this->pos++];
    }

    /**
     * المقارنات: >, <, >=, <=, ==, !=
     */
    private function parseComparison(array $ctx, string $ruleCode): float
    {
        $left = $this->parseAdditive($ctx, $ruleCode);

        while (($token = $this->peek()) !== null
            && $token['type'] === 'OP'
            && in_array($token['value'], ['>', '<', '>=', '<=', '==', '!='], true)
        ) {
            $op = $this->consume()['value'];
            $right = $this->parseAdditive($ctx, $ruleCode);

            $left = match ($op) {
                '>'  => $left > $right ? 1.0 : 0.0,
                '<'  => $left < $right ? 1.0 : 0.0,
                '>=' => $left >= $right ? 1.0 : 0.0,
                '<=' => $left <= $right ? 1.0 : 0.0,
                '==' => abs($left - $right) < 1e-9 ? 1.0 : 0.0,
                '!=' => abs($left - $right) >= 1e-9 ? 1.0 : 0.0,
            };
        }

        return $left;
    }

    /**
     * الجمع والطرح: +, -
     */
    private function parseAdditive(array $ctx, string $ruleCode): float
    {
        $left = $this->parseMultiplicative($ctx, $ruleCode);

        while (($token = $this->peek()) !== null
            && $token['type'] === 'OP'
            && in_array($token['value'], ['+', '-'], true)
        ) {
            $op = $this->consume()['value'];
            $right = $this->parseMultiplicative($ctx, $ruleCode);
            $left = ($op === '+') ? ($left + $right) : ($left - $right);
        }

        return $left;
    }

    /**
     * الضرب والقسمة: *, /
     */
    private function parseMultiplicative(array $ctx, string $ruleCode): float
    {
        $left = $this->parseUnary($ctx, $ruleCode);

        while (($token = $this->peek()) !== null
            && $token['type'] === 'OP'
            && in_array($token['value'], ['*', '/'], true)
        ) {
            $op = $this->consume()['value'];
            $right = $this->parseUnary($ctx, $ruleCode);

            if ($op === '*') {
                $left *= $right;
            } else {
                // حماية من القسمة على صفر
                $left = (abs($right) < 1e-12) ? 0.0 : ($left / $right);
            }
        }

        return $left;
    }

    /**
     * الإشارات الأحادية: +x, -x
     */
    private function parseUnary(array $ctx, string $ruleCode): float
    {
        $token = $this->peek();
        if ($token !== null && $token['type'] === 'OP' && in_array($token['value'], ['+', '-'], true)) {
            $op = $this->consume()['value'];
            $val = $this->parseUnary($ctx, $ruleCode);

            return $op === '-' ? -$val : $val;
        }

        return $this->parsePrimary($ctx, $ruleCode);
    }

    /**
     * القيم الأولية: أرقام، متغيرات، استدعاءات دوال، أو أقواس
     */
    private function parsePrimary(array $ctx, string $ruleCode): float
    {
        $token = $this->peek();
        if ($token === null) {
            throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): نهاية غير متوقعة للمعادلة.");
        }

        if ($token['type'] === 'NUMBER') {
            $this->consume();

            return (float) $token['value'];
        }

        if ($token['type'] === 'LPAREN') {
            $this->consume();
            $val = $this->parseComparison($ctx, $ruleCode);
            if ($this->peek() === null || $this->peek()['type'] !== 'RPAREN') {
                throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): قوس غير مغلق.");
            }
            $this->consume();

            return $val;
        }

        if ($token['type'] === 'IDENT') {
            $name = $this->consume()['value'];

            // استدعاء دالة (يتبعه قوس مفتوح)
            if ($this->peek() !== null && $this->peek()['type'] === 'LPAREN') {
                return $this->parseFunctionCall($name, $ctx, $ruleCode);
            }

            if (!array_key_exists($name, $ctx)) {
                throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): المتغير [{$name}] غير معرف في السياق الحسابي.");
            }

            return $ctx[$name];
        }

        throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): رمز غير متوقع [{$token['value']}].");
    }

    /**
     * تنفيذ الدوال الآمنة المسموحة داخل معادلات الرواتب
     */
    private function parseFunctionCall(string $funcName, array $ctx, string $ruleCode): float
    {
        // استهلاك '('
        $this->consume();

        $args = [];
        if ($this->peek() !== null && $this->peek()['type'] !== 'RPAREN') {
            $args[] = $this->parseComparison($ctx, $ruleCode);
            while ($this->peek() !== null && $this->peek()['type'] === 'COMMA') {
                $this->consume();
                $args[] = $this->parseComparison($ctx, $ruleCode);
            }
        }

        if ($this->peek() === null || $this->peek()['type'] !== 'RPAREN') {
            throw new Exception("خطأ في صيغة المعادلة الرياضية لقاعدة الراتب ({$ruleCode}): قوس الدالة {$funcName} غير مغلق.");
        }
        $this->consume();

        return match ($funcName) {
            'MAX' => !empty($args) ? (float) max($args) : 0.0,
            'MIN' => !empty($args) ? (float) min($args) : 0.0,
            'ABS' => isset($args[0]) ? abs($args[0]) : 0.0,
            'ROUND' => isset($args[0]) ? round($args[0], isset($args[1]) ? (int) $args[1] : 0) : 0.0,
            'IF' => count($args) === 3
                ? (abs($args[0]) > 1e-12 ? $args[1] : $args[2])
                : throw new Exception("الدالة IF في قاعدة الراتب ({$ruleCode}) تتطلب 3 معاملات: IF(الشرط, قيمة_التحقق, قيمة_عدم_التحقق)."),
            default => throw new Exception("الدالة [{$funcName}] غير مدعومة في معادلات الرواتب لقاعدة ({$ruleCode}). الدوال المدعومة: IF, MAX, MIN, ROUND, ABS."),
        };
    }
}
