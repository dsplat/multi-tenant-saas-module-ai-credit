<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Models;

use Illuminate\Database\Eloquent\Model;
use MultiTenantSaas\Concerns\BelongsToTenant;
use MultiTenantSaas\Concerns\HasGlobalId;

final class AiCreditEntry extends Model
{
    use BelongsToTenant, HasGlobalId;

    protected $primaryKey = 'ai_credit_entry_id';

    protected $fillable = ['tenant_id', 'user_id', 'kind', 'reference', 'state', 'amount_fen', 'remaining_fen', 'expires_at', 'details'];

    protected function casts(): array
    {
        return ['amount_fen' => 'integer', 'remaining_fen' => 'integer', 'details' => 'array', 'expires_at' => 'datetime', 'user_id' => 'integer'];
    }
}
