<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiUsageLog extends Model
{
    protected $table      = 'ai_usage_logs';
    public    $timestamps = false;

    protected $fillable = [
        'entity_type', 'entity_id', 'provider', 'model',
        'input_tokens', 'output_tokens', 'cost_usd', 'duration_ms',
        'status', 'error_message', 'prompt_version',
    ];

    protected $casts = [
        'input_tokens'  => 'integer',
        'output_tokens' => 'integer',
        'cost_usd'      => 'decimal:6',
        'duration_ms'   => 'integer',
        'created_at'    => 'datetime',
    ];

    public const PRICING = [
        'gpt-4o-mini'       => ['input' => 0.15,  'output' => 0.60],
        'gpt-4o'            => ['input' => 2.50,  'output' => 10.00],
        'gpt-4o-2024-11-20' => ['input' => 2.50,  'output' => 10.00],
        'o1-mini'           => ['input' => 1.10,  'output' => 4.40],
        'o1'                => ['input' => 15.00, 'output' => 60.00],
    ];

    public static function estimateCost(string $model, int $inputTokens, int $outputTokens): float
    {
        $pricing = self::PRICING[$model] ?? self::PRICING['gpt-4o-mini'];
        return ($inputTokens * $pricing['input'] + $outputTokens * $pricing['output']) / 1_000_000;
    }

    public static function record(
        string  $provider,
        string  $model,
        int     $inputTokens,
        int     $outputTokens,
        string  $status = 'success',
        ?string $entityType = null,
        ?string $entityId = null,
        ?string $errorMessage = null,
        ?string $promptVersion = null,
        int     $durationMs = 0,
    ): self {
        return self::create([
            'entity_type'    => $entityType,
            'entity_id'      => $entityId,
            'provider'       => $provider,
            'model'          => $model,
            'input_tokens'   => $inputTokens,
            'output_tokens'  => $outputTokens,
            'cost_usd'       => self::estimateCost($model, $inputTokens, $outputTokens),
            'duration_ms'    => $durationMs,
            'status'         => $status,
            'error_message'  => $errorMessage,
            'prompt_version' => $promptVersion,
        ]);
    }

    public static function todayCostUsd(): float
    {
        $success  = (float) static::where('status', 'success')->whereDate('created_at', today())->sum('cost_usd');
        $reserved = (float) static::where('status', 'reserved')->whereDate('created_at', today())->where('created_at', '>=', now()->subMinutes(10))->sum('cost_usd');
        return $success + $reserved;
    }

    public static function monthCostUsd(): float
    {
        $success  = (float) static::where('status', 'success')->whereYear('created_at', now()->year)->whereMonth('created_at', now()->month)->sum('cost_usd');
        $reserved = (float) static::where('status', 'reserved')->whereYear('created_at', now()->year)->whereMonth('created_at', now()->month)->where('created_at', '>=', now()->subMinutes(10))->sum('cost_usd');
        return $success + $reserved;
    }
}
