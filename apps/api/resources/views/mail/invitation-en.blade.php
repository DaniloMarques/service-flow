Hello,

{{ $inviter }} invited you to {{ $company }} on ServiceFlow, as {{ $role }}.

To accept, open the link below. It is valid for {{ $days }} days and can be used once:

{!! $link !!}

If you were not expecting this invitation, ignore this message.
@if ($demo)

Demonstration mode: this environment has no e-mail provider, so the message was not really sent.
@endif
