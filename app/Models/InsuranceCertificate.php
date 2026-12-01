<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A certificate of insurance the business issued, with the exact PDF that was delivered. */
class InsuranceCertificate extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id'];

    protected $casts = ['data' => 'array', 'issued_at' => 'datetime', 'voided_at' => 'datetime'];

    public function client(): BelongsTo { return $this->belongsTo(Client::class); }
    public function document(): BelongsTo { return $this->belongsTo(PrivateDocument::class, 'document_id'); }
    public function issuer(): BelongsTo { return $this->belongsTo(User::class, 'issued_by'); }

    public function verifyUrl(): string
    {
        return url('/verify/coi/'.$this->verify_code);
    }
}
