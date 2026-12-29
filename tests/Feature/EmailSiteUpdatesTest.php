<?php

use App\Console\Commands\EmailSiteUpdates;
use App\Mail\SiteUpdate;
use App\Models\User;
use App\Support\Changelog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

/** Each new Site Updates post is emailed once, to the admins who turned that email on. */
beforeEach(function () {
    Mail::fake();
    $this->storage = sys_get_temp_dir().'/site-updates-'.uniqid();
    mkdir($this->storage.'/app', 0755, true);
    $this->realStorage = storage_path();
    app()->useStoragePath($this->storage);
    $this->reader = User::factory()->create(['type' => 'a', 'notification_preferences' => ['site_updates' => true]]);
    $this->post = resource_path('changelog/2000-01-02-test-mailed.md');
});

afterEach(function () {
    @unlink($this->post);
    Changelog::flush();
    app()->useStoragePath($this->realStorage);
    File::deleteDirectory($this->storage);
});

function addSiteUpdate(string $file): void
{
    file_put_contents($file, "---\ntitle: A mailed post\n---\nSee [help](/help).\n\n![A screen](/images/changelog/x.jpg)\n");
    Changelog::flush();
}

test('the first run emails none of the posts already there', function () {
    $this->artisan('ei:email-site-updates')->assertSuccessful();

    Mail::assertNothingQueued();
    expect(json_decode(file_get_contents(EmailSiteUpdates::path()), true))
        ->toEqualCanonicalizing(Changelog::all()->pluck('slug')->all());
});

test('a new post is emailed once, whole, with addresses an inbox can open', function () {
    $this->artisan('ei:email-site-updates');
    addSiteUpdate($this->post);

    $this->artisan('ei:email-site-updates')->assertSuccessful();
    $this->artisan('ei:email-site-updates')->assertSuccessful();

    Mail::assertQueuedCount(1);
    Mail::assertQueued(SiteUpdate::class, function (SiteUpdate $mail) {
        $mail->assertHasSubject('Site update: A mailed post');
        $mail->assertSeeInHtml('href="'.url('/help').'"', false);
        $mail->assertSeeInHtml('src="'.url('/images/changelog/x.jpg').'"', false);
        $mail->assertSeeInHtml(route('changelog.show', 'test-mailed'), false);

        return $mail->hasTo($this->reader->email);
    });
});

test('only admins who turned it on get it: off for every admin until then, and never for anyone else', function () {
    $this->artisan('ei:email-site-updates');
    $untouched = User::factory()->create(['type' => 'a']);
    $off = User::factory()->create(['type' => 'a', 'notification_preferences' => ['site_updates' => false]]);
    $moderator = User::factory()->create(['type' => 'm', 'notification_preferences' => ['site_updates' => true]]);
    expect($untouched->wantsNotification('site_updates'))->toBeFalse()
        ->and($untouched->wantsNotification('events'))->toBeTrue();
    addSiteUpdate($this->post);

    $this->artisan('ei:email-site-updates')->assertSuccessful();

    Mail::assertQueuedCount(1);
    foreach ([$untouched, $off, $moderator] as $user) {
        Mail::assertNotQueued(SiteUpdate::class, fn ($mail) => $mail->hasTo($user->email));
    }
});

test('a post nobody had the email on for is not sent to someone who turns it on later', function () {
    $this->reader->forceFill(['notification_preferences' => null])->save();
    $this->artisan('ei:email-site-updates');
    addSiteUpdate($this->post);
    $this->artisan('ei:email-site-updates');

    $this->actingAs($this->reader)->patchJson('/api/account/notification-settings', ['site_updates' => true])
        ->assertOk()->assertJsonPath('settings.site_updates', true);
    $this->artisan('ei:email-site-updates');

    Mail::assertNothingQueued();
});

test('the email carries what the page shows above the text: takeaways or summary, and the cover', function () {
    $post = ['slug' => 'x', 'date' => now(), 'title' => 'T', 'summary' => 'The summary.', 'image' => '/images/changelog/c.jpg', 'image_alt' => 'Cover', 'takeaways' => [], 'html' => '<p>Text</p>'];
    $cover = 'src="'.url('/images/changelog/c.jpg').'"';

    (new SiteUpdate($post))->assertSeeInHtml('The summary.')->assertSeeInHtml($cover, false);

    // As on the page: takeaways replace the summary, own pictures replace the cover.
    (new SiteUpdate([...$post, 'takeaways' => ['First point'], 'html' => '<figure><img src="/a.jpg" alt=""></figure>']))
        ->assertSeeInHtml('First point')->assertDontSeeInHtml('The summary.')->assertDontSeeInHtml($cover, false);
});

test('when the queue fails nobody is emailed, and the next run sends it to everyone once', function () {
    $this->artisan('ei:email-site-updates');
    User::factory()->create(['type' => 'a', 'notification_preferences' => ['site_updates' => true]]);
    addSiteUpdate($this->post);

    // The real mailer and database queue; the second email fails to queue.
    Mail::swap(new MailManager($this->app));
    config(['queue.default' => 'database']);
    $pushed = 0;
    $fail = true;
    DB::listen(function ($query) use (&$pushed, &$fail) {
        if ($fail && str_contains($query->sql, 'insert into `jobs`') && ++$pushed === 2) {
            throw new RuntimeException('queue down');
        }
    });

    expect(fn () => Artisan::call('ei:email-site-updates'))->toThrow(RuntimeException::class, 'queue down');
    expect(DB::table('jobs')->count())->toBe(0);

    $fail = false;
    Artisan::call('ei:email-site-updates');
    Artisan::call('ei:email-site-updates');
    expect(DB::table('jobs')->count())->toBe(2);
});

test('it runs every hour', function () {
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ei:email-site-updates'));
    expect($task->expression)->toBe('40 * * * *');
});
