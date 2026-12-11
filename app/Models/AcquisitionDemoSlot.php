<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class AcquisitionDemoSlot extends Model
{
    public $incrementing=false;
    protected $keyType='string';
    protected $guarded=['*'];
    protected $casts=['starts_at'=>'immutable_datetime','owner_id'=>'integer'];
}
