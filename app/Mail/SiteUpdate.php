<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A copy of one Site Updates post (App\Support\Changelog), the whole text. */
class SiteUpdate extends Mailable
{
    use Queueable, SerializesModels;

    public string $title;

    public string $date;

    public string $url;

    public ?string $summary;

    /** @var array<int, string> */
    public array $takeaways;

    public ?string $cover;

    public string $coverAlt;

    public string $body;

    // Plain values, so it queues cleanly (as EventSubmittedNotification).
    public function __construct(array $post)
    {
        $this->title = $post['title'];
        $this->date = $post['date']->format('F j, Y');
        $this->url = route('changelog.show', $post['slug']);
        // What the page shows above the text (changelog/show.blade.php): the
        // takeaways, else the summary; the cover only when the post has no
        // captioned pictures of its own.
        $this->takeaways = $post['takeaways'];
        $this->summary = $post['takeaways'] ? null : $post['summary'];
        $this->cover = $post['image'] && ! str_contains($post['html'], '<figure') ? url($post['image']) : null;
        $this->coverAlt = $post['image_alt'];
        // An inbox has no site to resolve /images/... or /help against, and
        // no stylesheet to keep a wide screenshot inside the column.
        $this->body = str_replace(
            ['src="/', 'href="/', '<img ', '<figure>', '<figcaption>'],
            [
                'src="'.url('/').'/', 'href="'.url('/').'/',
                '<img style="max-width:100%;height:auto;border-radius:12px;border:1px solid #dddddd;" ',
                '<figure style="margin:24px 0;">',
                '<figcaption style="font-size:14px;color:#6a6a6a;margin-top:8px;">',
            ],
            $post['html']
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Site update: {$this->title}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.site-update');
    }
}
