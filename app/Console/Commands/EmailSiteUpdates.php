<?php

namespace App\Console\Commands;

use App\Mail\SiteUpdate;
use App\Models\User;
use App\Support\Changelog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Email each new Site Updates post (resources/changelog), once, to the admins
 * who turned that email on. Posts arrive with a deploy, so "new" means not yet
 * in the list this keeps in storage, which a deploy never touches.
 */
class EmailSiteUpdates extends Command
{
    protected $signature = 'ei:email-site-updates';

    protected $description = 'Email new Site Updates posts to the admins who asked for them';

    public function handle(): int
    {
        $posts = Changelog::all()->reverse();
        $done = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;

        // First run: everything already on the page counts as seen.
        if (! is_array($done)) {
            $this->remember($posts->pluck('slug')->all());
            $this->info('First run: noted the posts already there, emailed none.');

            return self::SUCCESS;
        }

        foreach ($posts->whereNotIn('slug', $done) as $post) {
            // Noted first: if the note cannot be written nothing is sent,
            // rather than the same email every hour.
            $this->remember([...$done, $post['slug']]);

            try {
                $count = $this->email($post);
            } catch (Throwable $e) {
                // Nothing was queued: the next run tries this post again.
                $this->remember($done);

                throw $e;
            }

            $done[] = $post['slug'];
            $this->info("{$post['title']}: emailed to {$count}.");
        }

        return self::SUCCESS;
    }

    /** Everyone or nobody: the queue is a database table, so a failure part way takes back the ones before it. */
    private function email(array $post): int
    {
        $readers = User::where('type', 'a')->get()->filter(fn (User $admin) => $admin->wantsNotification('site_updates'));

        DB::transaction(function () use ($readers, $post) {
            foreach ($readers as $admin) {
                Mail::to($admin)->queue(new SiteUpdate($post));
            }
        });

        return $readers->count();
    }

    public static function path(): string
    {
        return storage_path('app/site-updates-emailed.json');
    }

    private function remember(array $slugs): void
    {
        if (File::put(self::path(), json_encode(array_values($slugs)), true) === false) {
            throw new RuntimeException('Could not write '.self::path());
        }
    }
}
