<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
final class AcquisitionLead extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['*'];
    protected $hidden = ['request_key','payload_digest','contact_payload'];
    protected $casts = ['revision'=>'integer','assigned_to'=>'integer'];
    public function demoSlot(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(AcquisitionDemoSlot::class,'lead_id'); }
    public function pilot(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(AcquisitionPilot::class,'lead_id'); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class,'assigned_to'); }
}
