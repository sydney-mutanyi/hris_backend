<?php

namespace App\Http\Resources;

use App\Models\EmployeeDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EmployeeDocument */
class DocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $today = now(config('app.org_timezone'))->toDateString();
        $expires = $this->expires_on?->format('Y-m-d');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'category' => ['id' => $this->category->id, 'name' => $this->category->name],
            'original_name' => $this->original_name,
            'size' => $this->size,
            'issued_on' => $this->issued_on?->format('Y-m-d'),
            'expires_on' => $expires,
            'is_expired' => $expires !== null && $expires < $today,
            'is_superseded' => $this->replacement !== null,
            'replaces_id' => $this->replaces_id,
            'uploaded_by' => $this->uploader->name,
            'uploaded_at' => $this->created_at->toIso8601String(),
            // verified (part of the record), pending (handed in, awaiting HR) or rejected (returned with a note).
            'status' => $this->status,
            'reviewed_by' => $this->reviewer?->name,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_note' => $this->review_note,
        ];
    }
}
