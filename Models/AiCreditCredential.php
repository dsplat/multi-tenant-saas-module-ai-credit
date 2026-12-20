<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Models;

use Illuminate\Database\Eloquent\Model;
use MultiTenantSaas\Concerns\BelongsToTenant;
use MultiTenantSaas\Concerns\HasGlobalId;

final class AiCreditCredential extends Model
{
    use BelongsToTenant,HasGlobalId;

    protected $primaryKey = 'ai_credit_credential_id';

    protected $hidden = ['secret', 'username'];

    protected $fillable = ['tenant_id', 'user_id', 'gateway', 'username', 'secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted'];
    }
}
