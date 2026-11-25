<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'service_port_id',
    'pon',
    'pon_index',
    'ont_id',
    'flow_type',
    'vlan',
    'user_vlan',
    'tag_transform',
    'description',
    'admin_status',
    'admin_status_code',
    'oper_status',
    'status',
])]
class HuaweiServicePort extends Model
{
}
