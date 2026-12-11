<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class AcquisitionPilot extends Model
{
    public $incrementing=false;
    protected $keyType='string';
    protected $guarded=['*'];
    protected $hidden=['scope_cipher'];
    protected $casts=['revision'=>'integer','target'=>'integer','proposed_by'=>'integer','approved_by'=>'integer','starts_on'=>'immutable_date','ends_on'=>'immutable_date'];
}
