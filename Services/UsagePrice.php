<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use InvalidArgumentException;

/** 输入、输出分别按每百万 token 的整数分报价。 */
final readonly class UsagePrice
{
    private const SCALE = 1_000_000;

    public function __construct(public int $input, public int $output)
    {
        if (min($input, $output) < 1 || max($input, $output) > 100_000_000) {
            throw new InvalidArgumentException('缺失或无效的模型价格');
        }
    }

    /** @return array{fen:int,remainder:int} */
    public function charge(int $inputTokens, int $outputTokens, int $carry): array
    {
        if (min($inputTokens, $outputTokens, $carry) < 0 || $carry >= self::SCALE || max($inputTokens, $outputTokens) > 100_000_000) {
            throw new InvalidArgumentException('用量超出计量范围');
        }
        $weight = $inputTokens * $this->input + $outputTokens * $this->output + $carry;

        return ['fen' => intdiv($weight, self::SCALE), 'remainder' => $weight % self::SCALE];
    }

    public function hold(int $maxInput, int $maxOutput): int
    {
        $upper = $this->charge($maxInput, $maxOutput, 0);

        return $upper['fen'] + (int) ($upper['remainder'] > 0);
    }
}
