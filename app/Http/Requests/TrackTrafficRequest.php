<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TrackTrafficRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'session_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'path' => ['required', 'string', 'max:512', 'starts_with:/'],
            'referrer' => ['nullable', 'string', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
            'platform' => ['sometimes', 'required', 'in:website,app'],
        ];
    }
}
