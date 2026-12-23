<?php

namespace App\Mcp\Tools;

use App\Models\AuditLog;
use App\Models\Organizer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

/**
 * The one way a festival invitation is given: there is no button for it on
 * the site. Admin accounts only, on a connection with moderator powers
 * (User::isAdmin is credential-aware).
 */
#[Description('Admins only. Turn festival pages on or off for an organizer: while on, its team sees Festivals in their menu and can add a festival page (which waits for a moderator before it opens to visitors). Pass the organizer\'s slug or id. Turning it off keeps any festival the organizer already keeps.')]
class AllowFestivals extends Tool
{
    protected const ADMINS_ONLY = 'Admins only, and it needs a connection with moderator powers (the API key option, or "Include moderator powers" on the consent screen).';

    public function handle(Request $request): Response
    {
        if (! $request->user()->isAdmin()) {
            return Response::error(self::ADMINS_ONLY);
        }

        $validated = $request->validate([
            'organizer' => 'required|string|max:255',
            'allowed' => 'required|boolean',
        ]);

        // The slug first: "2024" may be one organizer's slug and another's id.
        $organizer = Organizer::where('slug', $validated['organizer'])->first()
            ?? (ctype_digit($validated['organizer']) ? Organizer::find((int) $validated['organizer']) : null);

        if (! $organizer) {
            return Response::error('No organizer with that slug or id.');
        }

        $allowed = filter_var($validated['allowed'], FILTER_VALIDATE_BOOLEAN);
        $changed = $organizer->allowsFestivals() !== $allowed;

        if ($changed) {
            // Not fillable on purpose (Organizer::$casts); saveQuietly keeps
            // the search index out of it, since nothing indexed changes.
            $organizer->forceFill(['can_create_festivals' => $allowed])->saveQuietly();

            AuditLog::record($organizer, $allowed ? 'organizer.festivals_allowed' : 'organizer.festivals_disallowed', $request->user(), ['allowed' => $allowed]);
        }

        $kept = \App\Models\EventCollection::where('editor_organizer_id', $organizer->id)->count();

        return Response::json([
            'message' => $changed
                ? ($allowed ? "Festival pages are on for {$organizer->name}: its team can add one from the Festivals page in their menu." : "Festival pages are off for {$organizer->name}.")
                : ($allowed ? "Festival pages were already on for {$organizer->name}." : "Festival pages were already off for {$organizer->name}."),
            'organizer' => [
                'id' => $organizer->id,
                'name' => $organizer->name,
                'slug' => $organizer->slug,
                'can_create_festivals' => $allowed,
                'festivals_kept' => $kept,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organizer' => $schema->string()->description('The organizer\'s slug (from whoami or its page address) or its numeric id.')->required(),
            'allowed' => $schema->boolean()->description('true to let its team add festival pages, false to stop that.')->required(),
        ];
    }
}
