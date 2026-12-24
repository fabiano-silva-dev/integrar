Olá,

{{ $remetente !== '' ? $remetente.' ('.$numero.')' : 'O número '.$numero }}{{ $empresas !== '' ? ', de '.$empresas.',' : '' }} pediu para falar com uma pessoa pelo WhatsApp do atendimento de notas fiscais.
@if($mensagem !== '')

Mensagem: "{{ $mensagem }}"
@endif

Responda pelo WhatsApp do escritório, na conversa com esse número. As respostas automáticas ficam pausadas nesse número até {{ $pausaAte }}; cada resposta enviada pelo escritório prorroga a pausa. Ao terminar, devolva ao atendimento automático no painel do Emissor Virtual:
{{ $painel }}

Esta mensagem foi enviada automaticamente.
