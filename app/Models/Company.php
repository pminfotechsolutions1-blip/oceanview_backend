<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    protected $fillable = [
        'company_name',
        'invoice_generate',
        'account_name',
    ];

    private $accountChanges = null;

    protected static function booted(): void
    {
        // Remember the previous account: transactions made before the change keep it (see accountNameAt)
        static::updated(function (Company $company) {
            $old = trim((string) $company->getOriginal('account_name'));
            $new = trim((string) $company->account_name);
            if ($old !== $new) {
                DB::table('company_account_changes')->insert([
                    'company_id' => $company->id,
                    'old_account' => $old,
                    'new_account' => $new,
                    'changed_at' => now(),
                ]);
            }
        });
    }

    /** Account name this company had at the given time ("Y-m-d H:i:s"); no time = the current account. */
    public function accountNameAt($when): string
    {
        if ($when) {
            $this->accountChanges ??= DB::table('company_account_changes')->where('company_id', $this->id)
                ->orderBy('changed_at')->orderBy('id')->get();
            // the first change after that time tells which account was in use until then
            $next = $this->accountChanges->first(fn ($c) => $c->changed_at > (string) $when);
            if ($next) {
                return trim((string) $next->old_account);
            }
        }
        return trim((string) $this->account_name);
    }
}
