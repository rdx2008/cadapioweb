<form method="post" action="{{ route('fiscal.documents.emit',$order->id) }}" class="stack-form">@csrf
<label>CPF ou CNPJ na nota (opcional)<input name="consumer_document" value="{{ old('consumer_document') }}" inputmode="numeric" maxlength="18" autocomplete="off"></label>
<label>Nome do consumidor (opcional)<input name="consumer_name" value="{{ old('consumer_name') }}" maxlength="120" autocomplete="off"></label>
<div class="actions"><button>Emitir nota fiscal</button></div></form>
