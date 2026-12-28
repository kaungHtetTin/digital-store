<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Topup extends Model
{
    public function toArray(): array
    {
        $data = parent::toArray();
        if (isset($data['method_snapshot'])) {
            $data['method_snapshot']['qr_url'] = ! empty($data['method_snapshot']['qr_path']) ? request()->getBaseUrl().'/api/v1/topups/'.$this->id.'/qr' : null;
            unset($data['method_snapshot']['qr_path']);
        }

        return $data;
    }

    protected $guarded = ['id'];

    protected $hidden = ['proof_path', 'proof_hash', 'private_review_note'];

    protected function casts(): array
    {
        return ['method_snapshot' => 'array', 'amount' => 'integer', 'submitted_amount' => 'integer', 'private_review_note' => 'encrypted'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
