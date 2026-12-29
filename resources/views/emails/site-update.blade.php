<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css?family=Sen&display=swap" rel="stylesheet">
</head>
<body style="margin:0;margin-top: 5%;">
    <div style="width: 100%;">
        <div style="max-width: 640px;margin: auto;padding: 3rem;border: 1px solid #e5e7eb;border-radius: 1rem;font-family: 'Sen', sans-serif;color: #374151;">
            <a href="{{ config('app.url') }}" style="display: block; text-decoration: none;margin-bottom: 2rem;">
                <img src="{{ config('app.url') }}/storage/website-files/Everything_Immersive_logo_Short.png" alt="EI" style="width: 40px; height: 40px;" />
            </a>
            <h1 style="color: #222222;font-size: 1.75rem;line-height: 1.25;margin: 0;">{{ $title }}</h1>
            <p style="color: #6d6d6d;font-size: 14px;margin: 12px 0 0;">Site Updates · {{ $date }}</p>

            <div style="border-top: 1px solid #E5E7EB; border-bottom: 1px solid #E5E7EB; padding: 16px 0; margin: 32px 0;font-size: 16px;line-height: 1.6;">
                @if($takeaways)
                    <p style="font-weight: bold;margin-bottom: 8px;">Key takeaways</p>
                    <ul style="margin-top: 0;">
                        @foreach($takeaways as $takeaway)
                            <li style="margin-bottom: 8px;">{{ $takeaway }}</li>
                        @endforeach
                    </ul>
                @elseif($summary)
                    <p>{{ $summary }}</p>
                @endif
                @if($cover)
                    <img src="{{ $cover }}" alt="{{ $coverAlt }}" style="max-width:100%;height:auto;border-radius:12px;border:1px solid #dddddd;">
                @endif
                {!! $body !!}
            </div>

            <a href="{{ $url }}" style="display: inline-block;color: white;font-weight: bold;background: linear-gradient(to right, #E41E53, #FF4E85);padding: 1rem 2rem;border-radius: 9999px;text-decoration: none;">
                See it on the site
            </a>
        </div>
    </div>
</body>
</html>
