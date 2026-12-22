Olá,

{{ $inviter }} convidou você para a empresa {{ $company }} no ServiceFlow, com o papel de {{ $role }}.

Para aceitar, abra o link abaixo. Ele vale por {{ $days }} dias e só pode ser usado uma vez:

{!! $link !!}

Se você não esperava este convite, ignore esta mensagem.
@if ($demo)

Modo de demonstração: este ambiente não tem provedor de e-mail, então a mensagem não foi enviada de verdade.
@endif
