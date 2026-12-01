<?php

namespace App\Support\Validation;

/**
 * Shared organizer validation pieces, used by StoreOrganizerRequest (web)
 * and the MCP CreateOrganizer tool so the contract can never drift.
 */
class OrganizerRules
{
    /**
     * @return array<int, string>
     */
    public static function name(): array
    {
        return [
            'required',
            'string',
            'max:80',
            // Must contain at least one letter or number (Unicode-aware), so
            // symbol/emoji-only names like "...", "👍" or "!!!" are rejected.
            // CJK / Cyrillic / Arabic names pass (those are \p{L} letters).
            'regex:/[\p{L}\p{N}]/u',
        ];
    }

    public static function description(): string
    {
        return 'required|string|min:1|max:2000';
    }

    /**
     * Social media and contact rules — safe to validate whenever present.
     */
    public static function contact(): array
    {
        return [
            'email' => 'nullable|email',
            'website' => ['nullable', 'url', 'regex:/^https:\/\//'],
            'instagramHandle' => 'nullable|string|max:30',
            'twitterHandle' => 'nullable|string|max:15',
            'facebookHandle' => 'nullable|string|max:50',
            'patreon' => 'nullable|string|max:30',
            'threadsHandle' => ['nullable', 'string', 'max:31', 'regex:/^@?[A-Za-z0-9._]+$/'],
            // A Bluesky handle is a domain name: name.bsky.social or the organization's own.
            'blueskyHandle' => ['nullable', 'string', 'max:253', 'regex:/^@?([A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/'],
            'linkedinUrl' => self::linkedinRule(),
        ];
    }

    /**
     * A LinkedIn page link, as LinkedIn makes them: linkedin.com (or a country's
     * uk.linkedin.com) then company, in (a person), school or showcase, then the
     * page's name (LinkedIn allows 3 to 100 characters for a person's; non-Latin
     * names arrive %-encoded, so longer). https:// may be left off, and anything
     * after the name (?trk=..., /about/) is allowed in: linkedinCanonical() drops it.
     */
    public const LINKEDIN = '#^(?:https?://)?(?:[a-z]{2,3}\.)?linkedin\.com/(company|in|school|showcase)/([A-Za-z0-9\-_.%]{2,300})(?:[/?\#]\S*)?$#i';

    /** @return array<int, string> */
    public static function linkedinRule(): array
    {
        // A pasted link with tracking on the end can be long; what is kept is short.
        return ['sometimes', 'nullable', 'string', 'max:2000', 'regex:'.self::LINKEDIN];
    }

    /** The one way a LinkedIn link is kept: https://www.linkedin.com/company/name. */
    public static function linkedinCanonical(?string $url): ?string
    {
        if (! filled($url) || ! preg_match(self::LINKEDIN, trim($url), $match)) {
            return filled($url) ? $url : null;
        }

        return 'https://www.linkedin.com/'.strtolower($match[1]).'/'.$match[2];
    }

    /** The fields shown with an "@" in front, stored without one. */
    public const AT_HANDLES = ['instagramHandle', 'twitterHandle', 'threadsHandle', 'blueskyHandle'];

    /** The contact fields an organizer saves (web form and MCP tools alike). */
    public const CONTACT_FIELDS = ['email', 'website', 'instagramHandle', 'twitterHandle', 'facebookHandle', 'patreon', 'threadsHandle', 'blueskyHandle', 'linkedinUrl'];

    /**
     * Tidies validated contact fields before saving: no leading "@" on a
     * handle (see normalizeHandle()), and a LinkedIn link kept one way (linkedinCanonical()).
     */
    public static function tidy(array $data): array
    {
        foreach (self::AT_HANDLES as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::normalizeHandle($data[$field]);
            }
        }

        if (array_key_exists('linkedinUrl', $data)) {
            $data['linkedinUrl'] = self::linkedinCanonical($data['linkedinUrl']);
        }

        return $data;
    }

    /**
     * Every display site (organizer page, org's own settings sidebar, admin
     * review) prepends its own "@" to instagramHandle/twitterHandle — a
     * stored value that already starts with "@" (someone typed "@handle"
     * instead of "handle") renders as "@@handle" there, and silently breaks
     * the profile link URLs built from the raw value
     * (instagram.com/@handle is invalid). facebookHandle/patreon are never
     * "@"-prefixed on display, so this is deliberately Instagram/Twitter-only.
     */
    public static function normalizeHandle(?string $handle): ?string
    {
        if ($handle === null) {
            return null;
        }

        return ltrim(trim($handle), '@') ?: null;
    }

    public static function messages(): array
    {
        return [
            'name.required' => 'The name is required.',
            'name.max' => 'The name may not be greater than 80 characters.',
            'name.regex' => 'The name must contain at least one letter or number.',
            'description.required' => 'The description is required.',
            'description.min' => 'The description must be at least 1 character.',
            'description.max' => 'The description may not be greater than 2000 characters.',
            'email.email' => 'The email must be a valid email address.',
            'website.url' => 'The website must be a valid URL.',
            'website.regex' => 'The website must start with https://',
            'instagramHandle.max' => 'The Instagram handle may not be greater than 30 characters.',
            'twitterHandle.max' => 'The Twitter handle may not be greater than 15 characters.',
            'facebookHandle.max' => 'The Facebook handle may not be greater than 50 characters.',
            'patreon.max' => 'The Patreon handle may not be greater than 30 characters.',
            'threadsHandle.max' => 'The Threads handle may not be greater than 30 characters.',
            'threadsHandle.regex' => 'A Threads handle has only letters, numbers, periods and underscores.',
            'blueskyHandle.max' => 'The Bluesky handle is too long.',
            'blueskyHandle.regex' => 'A Bluesky handle looks like name.bsky.social.',
            'linkedinUrl.max' => 'The LinkedIn link is too long.',
            'linkedinUrl.regex' => 'Paste the link to a LinkedIn page, like linkedin.com/company/your-company.',
            'image.required' => 'An image file is required.',
            'image.image' => 'The file must be an image.',
            'image.mimes' => 'The image must be a file of type: jpeg, png, jpg, webp, avif.',
            'image.max' => 'The image may not be greater than 8MB.',
        ];
    }
}
