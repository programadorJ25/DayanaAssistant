<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    // Estado de captura
    public const RECEIPT_RECEIVED = 'receipt_received';
    public const PENDING_PROCESSING = 'pending_processing';
    public const PENDING_CONFIRMATION = 'pending_confirmation';
    public const CONFIRMED = 'confirmed';
    public const DISCARDED = 'discarded';

    // Estado de comprobación
    public const PROOF_PENDING = 'pending';
    public const PROOF_VERIFIED = 'verified';

    public const SOURCE_RECEIPT = 'telegram_receipt';
    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'user_id', 'workspace_id', 'project_id', 'drive_file_id',
        'source', 'status', 'proof_status',
        'merchant', 'concept', 'category', 'trip_name', 'folio',
        'expense_date', 'expense_time', 'date_source',
        'total_amount', 'subtotal_amount', 'tax_amount',
        'currency', 'currency_source',
        'payment_method', 'payment_last4', 'reimbursable',
        'source_update_id', 'telegram_file_unique_id', 'telegram_file_id',
        'receipt_name', 'receipt_mime', 'receipt_sha256',
        'extraction', 'ocr_attempts', 'ocr_error',
        'confirmed_at', 'verified_at',
    ];

    protected $casts = [
        // Cadenas con 2 decimales: nunca float.
        'total_amount' => 'decimal:2',
        'subtotal_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'expense_date' => 'date:Y-m-d',
        'extraction' => 'array',
        'ocr_attempts' => 'integer',
        'reimbursable' => 'boolean',
        'confirmed_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function driveFile()
    {
        return $this->belongsTo(DriveFile::class);
    }
}
