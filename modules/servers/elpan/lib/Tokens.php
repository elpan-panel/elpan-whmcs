<?php

declare(strict_types=1);

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

namespace Elpan\Whmcs;

/**
 * AI amounts in tokens (elpan-issues plans/site-builder-tokens.md): what
 * AI Site Builder and the AI budget count in, a whole number of them. The
 * server takes whole tokens; a WHMCS administrator may write them as the
 * panel shows them, `500 TOK`, `300 kTOK`, `1.5 MTOK`, or shorter, `300k`,
 * `1.5M`, and the module sends the whole number.
 */
final class Tokens
{
    /** The prefixes, as powers of ten. */
    private const PREFIXES = ['' => 0, 'k' => 3, 'm' => 6, 'g' => 9];

    /** One amount: a number, a prefix, the unit (each but the number optional). */
    private const AMOUNT = '(\d{1,3}(?:,\d{3})+|\d+(?:\.\d+)?)\s*([kmg]?)\s*(?:tok|tokens?)?';

    /**
     * The whole number of tokens an amount says: `3000000`, `3,000,000`,
     * `3M`, `3 MTOK`, `1.5 MTOK`, `300k`, `500 TOK`. Null when it is not one,
     * or not a whole number of tokens (`1.5`, `1.2345k`).
     */
    public static function parse(string $value): ?int
    {
        if (preg_match('/^' . self::AMOUNT . '$/i', trim($value), $m) !== 1) {
            return null;
        }

        return self::amount($m[1], $m[2]);
    }

    /**
     * A rate in RateLimiter notation with every amount in whole tokens,
     * whatever the policy of each part (elpan-issues
     * plans/site-builder-limit-policies.md): a fixed window's amount
     * (`fixed:1.5M/PT5H` is `fixed:1500000/PT5H`), a sliding window's
     * (`6 MTOK/P7D` is `6000000/P7D`), an anchored window's
     * (`anchored:4M/P1M/15th` is `anchored:4000000/P1M/15th`), and a token
     * bucket's refill and burst (`250k/PT1H/1.5M` is `250000/PT1H/1500000`).
     * The intervals and an anchored window's start are left as they are, and so is an amount that is not one, for the server to
     * refuse and say why.
     */
    public static function inNotation(string $notation): string
    {
        $parts = explode(',', $notation);

        foreach ($parts as $i => $part) {
            $prefix = '';

            if (preg_match('/^(\s*[a-z]+:)(.*)$/is', $part, $m) === 1) {
                [$prefix, $part] = [$m[1], $m[2]];
            }

            $fields = explode('/', $part);

            // An amount is the first field and, in a token bucket, the third;
            // the second is the interval. An anchored window's third is where
            // it starts.
            $anchored = strtolower(trim($prefix)) === 'anchored:';

            foreach ($anchored ? [0] : [0, 2] as $position) {
                if (!isset($fields[$position]) || \count($fields) < 2) {
                    continue;
                }

                $tokens = self::parse($fields[$position]);

                if ($tokens !== null) {
                    $fields[$position] = (string) $tokens;
                }
            }

            $parts[$i] = $prefix . implode('/', $fields);
        }

        return implode(',', $parts);
    }

    /**
     * The tokens a whole number and a prefix make; null when that is not
     * a whole number, or too large to be one.
     */
    private static function amount(string $number, string $prefix): ?int
    {
        $exponent = self::PREFIXES[strtolower($prefix)];
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '', $number)), 2, '');
        $fraction = rtrim($fraction, '0');

        if (\strlen($fraction) > $exponent) {
            return null;
        }

        $digits = ltrim($whole . str_pad($fraction, $exponent, '0'), '0');

        if (\strlen($digits) > 15) {
            return null;
        }

        return (int) $digits;
    }
}
