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
    /** @param  array<int, string>  $unchanged  fields sent back exactly as saved (see unchanged()) */
    public static function contact(array $unchanged = []): array
    {
        $rules = [
            'email' => 'nullable|email',
            'website' => ['nullable', 'url', 'regex:/^https:\/\//'],
            // Each site's own rules for a name (run tidyLinks() first, so a pasted
            // profile link or "@name" arrives as the name alone):
            // Instagram and Threads (an Instagram name) 30 letters, numbers, . and _;
            // X 15 letters, numbers and _; Facebook a page name of letters, numbers,
            // . and -, or one of its own page links (profile.php?id=, groups/,
            // people/, share/), which work after facebook.com/ as they are.
            'instagramHandle' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._]+$/'],
            'twitterHandle' => ['nullable', 'string', 'max:15', 'regex:/^[A-Za-z0-9_]+$/'],
            'facebookHandle' => ['nullable', 'string', 'max:100', 'regex:'.self::FACEBOOK],
            'patreon' => 'nullable|string|max:30',
            'threadsHandle' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._]+$/'],
            // A Bluesky handle is a domain name: name.bsky.social or the organization's own.
            'blueskyHandle' => ['nullable', 'string', 'max:253', 'regex:/^([A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/'],
            'linkedinUrl' => self::linkedinRule(),
        ];

        // Saved before these rules, some names are not real ones ("We Players").
        // Sent back unchanged (the settings page sends every box), such a name is
        // let through, so the organization can still save its other boxes.
        foreach (array_intersect($unchanged, self::CHECKED_NAMES) as $field) {
            $rules[$field] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    /**
     * The checked names sent back exactly as the organization has them saved.
     *
     * @param  array<string, mixed>  $sent
     * @return array<int, string>
     */
    public static function unchanged(?\App\Models\Organizer $organizer, array $sent): array
    {
        if (! $organizer) {
            return [];
        }

        return array_values(array_filter(self::CHECKED_NAMES, fn ($field) => array_key_exists($field, $sent)
            && filled($organizer->{$field}) && $sent[$field] === $organizer->{$field}));
    }

    /** A Facebook page name, or one of Facebook's own page links (p/Name-123 is a page with no name of its own). */
    public const FACEBOOK = '#^(?:[A-Za-z0-9.\-]{1,50}|profile\.php\?id=\d+|groups/[A-Za-z0-9.\-]+|people/[A-Za-z0-9.%\-]+/\d+|p/[A-Za-z0-9.%\-]+|share/(?:[a-z]/)?[A-Za-z0-9]+)$#i';

    /** A site's own words in its links, never someone's name: a link to a post, a login page, a search. */
    private const NOT_NAMES = ['p', 'pages', 'pg', 'events', 'watch', 'share', 'groups', 'people', 'reel', 'reels', 'explore', 'stories', 'i', 'intent', 'home', 'search', 'hashtag', 'profile.php', 'l.php', 'login', 'tv'];

    /** The names checked against each site's rules (above). */
    public const CHECKED_NAMES = ['instagramHandle', 'twitterHandle', 'facebookHandle', 'threadsHandle', 'blueskyHandle', 'linkedinUrl'];

    /** Where each name comes from, to read it out of a pasted profile link. */
    private const SITES = [
        'instagramHandle' => '(?:www\.)?instagram\.com',
        'facebookHandle' => '(?:[a-z-]+\.)?(?:facebook|fb)\.com',
        'twitterHandle' => '(?:www\.|mobile\.)?(?:twitter|x)\.com',
        'tiktokHandle' => '(?:www\.)?tiktok\.com',
        'threadsHandle' => '(?:www\.)?threads\.(?:com|net)',
        'blueskyHandle' => '(?:www\.)?bsky\.app/profile',
    ];

    /**
     * Before the rules: a pasted profile link, "@name" or "name/" becomes the
     * name alone (instagram.com/name/?hl=en is name). A Facebook link that is
     * not a page name (profile.php?id=, groups/, people/, share/) keeps its
     * path, which works after facebook.com/. Only the fields given are touched.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the tidied fields only
     */
    public static function tidyLinks(array $input): array
    {
        $tidied = [];
        foreach (self::SITES as $field => $host) {
            if (! array_key_exists($field, $input) || ! is_string($input[$field])) {
                continue;
            }
            $raw = trim($input[$field]);
            $value = preg_replace('#^(?:https?://)?(?:'.$host.')(?:/|$)#i', '', $raw, 1, $fromSite);
            $value = ltrim($value, '/@');
            if ($field === 'facebookHandle' && preg_match('#^(profile\.php\?id=\d+|groups/[^/?\#\s]+|share/(?:[a-z]/)?[^/?\#\s]+|people/[^/?\#\s]+/\d+|p/[^/?\#\s]+)#i', $value, $page)) {
                $value = $page[1];
            } elseif (preg_match('#^([^/?\#\s]+)(?:/?$|/?[?\#]|/)#', $value, $name) && $value !== $name[1]) {
                // A name with the rest of a link after it: kept when it is the
                // site's own link (instagram.com/name/reels), or just "name/" or
                // "name?hl=en". Another site's link (linktr.ee/name), or a link to
                // a post, a login page or a search (instagram.com/p/C1x2), is left
                // whole, so the rule refuses it and says why.
                $justName = preg_match('#^[^/?\#\s]+/?(?:[?\#].*)?$#', $value);
                $value = ($fromSite || $justName) && ! in_array(strtolower($name[1]), self::NOT_NAMES, true) ? $name[1] : $raw;
            }
            if (in_array(strtolower($value), self::NOT_NAMES, true)) {
                $value = $raw;
            }
            $tidied[$field] = $value === '' ? null : $value;
        }

        return $tidied;
    }

    /**
     * A LinkedIn page link, as LinkedIn makes them: linkedin.com (or a country's
     * uk.linkedin.com) then company, in (a person), school or showcase, then the
     * page's name (LinkedIn allows 3 to 100 characters for a person's; non-Latin
     * names arrive %-encoded, so longer). https:// may be left off, and anything
     * after the name (?trk=..., /about/) is allowed in: linkedinCanonical() drops it.
     */
    public const LINKEDIN = '#^(?:https?://)?(?:[a-z]{1,3}\.)?linkedin\.com/(company|in|school|showcase)/([A-Za-z0-9\-_.%]{2,220})(?:[/?\#]\S*)?$#i';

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
            'instagramHandle.max' => 'An Instagram name is 30 characters at most.',
            'instagramHandle.regex' => 'An Instagram name has only letters, numbers, periods and underscores (no spaces).',
            'twitterHandle.max' => 'An X name is 15 characters at most.',
            'twitterHandle.regex' => 'An X name has only letters, numbers and underscores (no spaces).',
            'facebookHandle.max' => 'That Facebook name is too long.',
            'facebookHandle.regex' => 'Paste the link to the Facebook page, or its name after facebook.com/ (no spaces).',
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
