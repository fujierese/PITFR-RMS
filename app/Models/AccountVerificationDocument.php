<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** DEC15-005: an earlier verification upload, kept (superseded) after a replacement. */
class AccountVerificationDocument extends Model
{
    protected $fillable = [
        'user_id', 'kind', 'document_type', 'file_path', 'document_period', 'status', 'submitted_at', 'superseded_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'superseded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return $this->kind === 'affiliation'
            ? (\App\Support\AccountVerificationDocuments::AFFILIATION_TYPES[$this->document_type ?? ''] ?? 'Proof of current affiliation')
            : (User::VERIFICATION_ID_TYPES[$this->document_type ?? ''] ?? 'ID');
    }
}
