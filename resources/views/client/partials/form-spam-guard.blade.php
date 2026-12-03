{{--
    The honeypot input and the encrypted render time for FormSpamGuard.

    The honeypot is hidden off-canvas rather than with display:none, and
    carries autocomplete="off" and tabindex="-1", so a browser never fills it
    and keyboard users never land on it. A script reading the HTML still sees
    an ordinary text input.

    The stamp is always rendered, whether or not a minimum time is set: it has
    to be in the forms already open when an operator turns the timing screen
    on, or those visitors are refused for posting a form that carried none.
--}}
<div aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;">
    <label for="{{ \App\Services\FormSpamGuard::FIELD }}">{{ __('client.form.leave_blank') }}</label>
    <input type="text"
           id="{{ \App\Services\FormSpamGuard::FIELD }}"
           name="{{ \App\Services\FormSpamGuard::FIELD }}"
           value=""
           autocomplete="off"
           tabindex="-1">
</div>
<input type="hidden" name="{{ \App\Services\FormSpamGuard::STAMP }}" value="{{ app(\App\Services\FormSpamGuard::class)->stamp() }}">
