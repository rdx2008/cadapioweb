@csrf
<label>Nome da campanha<input name="name" required maxlength="100" value="{{ old('name', $campaign->name ?? '') }}"></label>
<label>Público
    <select name="segment" required>
        @foreach(\App\Services\CustomerCampaigns::SEGMENTS as $key => $text)
            <option value="{{ $key }}" @selected(old('segment', $campaign->segment ?? 'inactive') === $key)>{{ $text }}</option>
        @endforeach
    </select>
</label>
<label class="full">Mensagem<textarea name="message" rows="4" required maxlength="500">{{ old('message', $campaign->message ?? '') }}</textarea>
    <small>O cardápio e a opção de parar de receber ofertas são adicionados à mensagem.</small>
</label>
<button>{{ isset($campaign) ? 'Salvar rascunho' : 'Criar rascunho' }}</button>
