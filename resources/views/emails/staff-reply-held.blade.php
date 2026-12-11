<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
<h2 style="color:#405189;">{{ $companyName }}</h2>

<p>{{ __('email.staff_reply_held.body', ['tid' => $tid, 'title' => $title]) }}</p>

<p>{{ __('email.staff_reply_held.reason') }}</p>

<p>{{ __('email.staff_reply_held.next') }}</p>

@include('emails.partials.action', ['url' => $ticketUrl, 'label' => __('email.common.view_ticket')])

<p style="color:#888;font-size:12px;margin-top:30px;">{{ __('email.common.footer') }}</p>
</body></html>
