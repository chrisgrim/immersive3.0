<?php

namespace App\Http\Requests;

use App\Support\Validation\OrganizerRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreOrganizerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [];

        // On create there is no bound {organizer}, so name + description are required.
        // On update we only validate the fields actually being changed (partial update).
        $isCreating = $this->route('organizer') === null;

        if ($isCreating || $this->has('name')) {
            $rules['name'] = OrganizerRules::name();
        }

        if ($isCreating || $this->has('description')) {
            $rules['description'] = OrganizerRules::description();
        }

        // Only apply image rules if image is being updated
        if ($this->hasFile('image')) {
            $rules['image'] = 'required|file|mimes:jpeg,png,jpg,webp,avif|max:8192';
        }

        // Social media and contact rules - always validate if present. A name
        // saved before the rules and sent back unchanged is let through.
        $rules += OrganizerRules::contact(OrganizerRules::unchanged($this->route('organizer'), $this->all()));

        return $rules;
    }

    /** A pasted profile link or "@name" becomes the name alone, before the rules. */
    protected function prepareForValidation(): void
    {
        // A name sent back exactly as saved is left as it is, so unchanged()
        // still sees it as unchanged (tidying "@a / @b" would make it new).
        $unchanged = OrganizerRules::unchanged($this->route('organizer'), $this->all());
        $this->merge(array_diff_key(OrganizerRules::tidyLinks($this->all()), array_flip($unchanged)));
    }

    public function messages(): array
    {
        return OrganizerRules::messages();
    }
}
