<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                      => $this->id,
            'full_name'               => $this->full_name,
            'username'                => $this->username,
            'email'                   => $this->email,
            'phone'                   => $this->phone,
            'status'                  => $this->status,
            'default_cost_center_id'  => $this->default_cost_center_id,
            'default_warehouse_id'    => $this->default_warehouse_id,
            'default_box_id'          => $this->default_box_id,
            'default_bank_account_id' => $this->default_bank_account_id,
            'default_pos_terminal_id' => $this->default_pos_terminal_id,
            'stock_control'           => (bool) ($this->stock_control ?? true),
            'department_id'           => $this->employee?->department_id,
            'employee_id'             => $this->employee?->id,
            'created_at'              => $this->created_at->toDateTimeString(),
            'roles'                   => RoleResource::collection($this->whenLoaded('roles')),
        ];
    }
}