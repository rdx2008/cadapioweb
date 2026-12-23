@php($fiscal=Illuminate\Support\Facades\DB::table('store_fiscal_settings')->where('store_id',$store->id)->first())
@php($certificateExpired=$fiscal?->certificate_valid_until && Illuminate\Support\Carbon::parse($fiscal->certificate_valid_until)->isPast())
<h2>Nota fiscal (NFC-e)</h2>
<p>Cadastre os dados fiscais da loja e envie o certificado digital A1. Os códigos fiscais e a tributação devem ser definidos com o contador da empresa. O sistema apenas monta a nota com o que for informado e transmite à SEFAZ do estado.</p>
<p class="muted">Comece pelo ambiente de <strong>teste</strong>: as notas emitidas nele não têm valor fiscal. Mude para produção somente depois de validar a emissão com o contador.</p>
<form action="{{ route('fiscal.settings.save',$store->id) }}" method="post" class="fields">@csrf<input type="hidden" name="settings_section" value="fiscal">
<label>Emissão fiscal<select name="enabled"><option value="0" @selected(!old('enabled',$fiscal?->enabled))>Desligada</option><option value="1" @selected(old('enabled',$fiscal?->enabled))>Ligada</option></select></label>
<label>Ambiente<select name="fiscal_environment"><option value="homologacao" @selected(old('fiscal_environment',old('environment',$fiscal->environment??'homologacao'))==='homologacao')>Teste (sem valor fiscal)</option><option value="producao" @selected(old('fiscal_environment',old('environment',$fiscal->environment??''))==='producao')>Produção (valor fiscal)</option></select></label>
<label class="full"><input type="checkbox" name="confirm_production" value="1" @checked(old('confirm_production'))> Confirmo que a loja está pronta para emitir notas com valor fiscal (necessário ao mudar para produção).</label>
<label>Emitir<select name="emission_mode"><option value="manual" @selected(old('emission_mode',$fiscal->emission_mode??'manual')==='manual')>Manualmente, pelo pedido</option><option value="automatic" @selected(old('emission_mode',$fiscal->emission_mode??'')==='automatic')>Automaticamente após o pagamento confirmado</option></select></label>
<label>Razão social<input name="legal_name" value="{{ old('legal_name',$fiscal->legal_name??'') }}" maxlength="120" autocomplete="off"></label>
<label>Nome fantasia<input name="trade_name" value="{{ old('trade_name',$fiscal->trade_name??'') }}" maxlength="120" autocomplete="off"></label>
<label>CNPJ<input name="cnpj" value="{{ old('cnpj',$fiscal->cnpj??'') }}" inputmode="numeric" maxlength="18" autocomplete="off"></label>
<label>Inscrição estadual<input name="state_registration" value="{{ old('state_registration',$fiscal->state_registration??'') }}" maxlength="20" autocomplete="off"></label>
<label>Regime tributário<select name="tax_regime">@foreach([1=>'Simples Nacional',2=>'Simples Nacional, excesso de sublimite',3=>'Regime normal',4=>'MEI'] as $value=>$label)<option value="{{ $value }}" @selected((int)old('tax_regime',$fiscal->tax_regime??1)===$value)>{{ $label }}</option>@endforeach</select></label>
<label>CEP<input name="postcode" value="{{ old('postcode',$fiscal->postcode??'') }}" inputmode="numeric" maxlength="9" autocomplete="off"></label>
<label>Rua<input name="street" value="{{ old('street',$fiscal->street??'') }}" maxlength="120" autocomplete="off"></label>
<label>Número<input name="street_number" value="{{ old('street_number',$fiscal->street_number??'') }}" maxlength="20" autocomplete="off"></label>
<label>Complemento<input name="complement" value="{{ old('complement',$fiscal->complement??'') }}" maxlength="60" autocomplete="off"></label>
<label>Bairro<input name="district" value="{{ old('district',$fiscal->district??'') }}" maxlength="80" autocomplete="off"></label>
<label>Cidade<input name="city" value="{{ old('city',$fiscal->city??'') }}" maxlength="80" autocomplete="off"></label>
<label>Código IBGE do município<input name="city_ibge_code" value="{{ old('city_ibge_code',$fiscal->city_ibge_code??'') }}" inputmode="numeric" maxlength="7" autocomplete="off"></label>
<label>UF<input name="state_code" value="{{ old('state_code',$fiscal->state_code??'') }}" maxlength="2" autocomplete="off" style="text-transform:uppercase"></label>
<label>Telefone<input name="phone" value="{{ old('phone',$fiscal->phone??'') }}" inputmode="tel" maxlength="20" autocomplete="off"></label>
<label>ID do CSC (token da NFC-e)<input name="csc_id" value="{{ old('csc_id',$fiscal->csc_id??'') }}" maxlength="6" autocomplete="off"></label>
<label>CSC<input type="password" name="csc" maxlength="64" autocomplete="new-password" placeholder="{{ $fiscal?->csc?'CSC cadastrado; vazio para manter':'Informe o CSC gerado na SEFAZ' }}"></label>
<p class="muted full">O CSC é gerado gratuitamente no portal da SEFAZ do seu estado, na área de NFC-e. Ele é guardado criptografado e nunca é exibido novamente.</p>
<label>Série<input type="number" name="series" min="1" max="999" value="{{ old('series',$fiscal->series??1) }}"></label>
<label>Próximo número<input type="number" name="next_number" min="1" max="999999999" value="{{ old('next_number',$fiscal->next_number??1) }}"><input type="hidden" name="next_number_original" value="{{ $fiscal->next_number??1 }}"></label>
<p class="muted full">Altere a série ou o número somente se orientado pelo contador, por exemplo ao migrar de outro emissor. Números já usados pelo sistema não podem ser reaproveitados.</p>
<label class="full">Informações complementares na nota (opcional)<input name="additional_info" value="{{ old('additional_info',$fiscal->additional_info??'') }}" maxlength="500" autocomplete="off"></label>
<h3 class="full">Padrão fiscal dos produtos</h3>
<p class="muted full">Usado em todo produto que não tiver dados próprios. Cada produto pode ter valores diferentes na tela de edição do produto.</p>
<label>NCM padrão<input name="default_ncm" value="{{ old('default_ncm',$fiscal->default_ncm??'') }}" inputmode="numeric" maxlength="10" autocomplete="off"></label>
<label>CFOP padrão<input name="default_cfop" value="{{ old('default_cfop',$fiscal->default_cfop??'5102') }}" inputmode="numeric" maxlength="4" autocomplete="off"></label>
<label>Origem da mercadoria<select name="default_origin">@foreach(App\Services\Fiscal\FiscalCatalog::ORIGINS as $value=>$label)<option value="{{ $value }}" @selected((int)old('default_origin',$fiscal->default_origin??0)===$value)>{{ $value }} · {{ $label }}</option>@endforeach</select></label>
<label>ICMS: CSOSN (Simples) ou CST (regime normal)<input name="default_icms_code" value="{{ old('default_icms_code',$fiscal->default_icms_code??'102') }}" inputmode="numeric" maxlength="3" autocomplete="off"></label>
<label>Alíquota de ICMS (%)<input name="default_icms_rate" value="{{ old('default_icms_rate',isset($fiscal)?number_format((float)$fiscal->default_icms_rate,2,',',''):'0,00') }}" inputmode="decimal" autocomplete="off"></label>
<label>PIS: CST<input name="default_pis_cst" value="{{ old('default_pis_cst',$fiscal->default_pis_cst??'49') }}" inputmode="numeric" maxlength="2" autocomplete="off"></label>
<label>Alíquota de PIS (%)<input name="default_pis_rate" value="{{ old('default_pis_rate',isset($fiscal)?number_format((float)$fiscal->default_pis_rate,4,',',''):'0,0000') }}" inputmode="decimal" autocomplete="off"></label>
<label>COFINS: CST<input name="default_cofins_cst" value="{{ old('default_cofins_cst',$fiscal->default_cofins_cst??'49') }}" inputmode="numeric" maxlength="2" autocomplete="off"></label>
<label>Alíquota de COFINS (%)<input name="default_cofins_rate" value="{{ old('default_cofins_rate',isset($fiscal)?number_format((float)$fiscal->default_cofins_rate,4,',',''):'0,0000') }}" inputmode="decimal" autocomplete="off"></label>
<label>Unidade comercial<input name="default_unit" value="{{ old('default_unit',$fiscal->default_unit??'UN') }}" maxlength="6" autocomplete="off"></label>
<div class="actions full"><button>Salvar dados fiscais</button><span data-settings-save-status class="muted" role="status"></span></div></form>
<h3>Certificado digital A1</h3>
@if($fiscal?->certificate_path)
<p>Certificado cadastrado: {{ $fiscal->certificate_subject }}<br>CNPJ do certificado: {{ $fiscal->certificate_cnpj }}<br>Válido até {{ Illuminate\Support\Carbon::parse($fiscal->certificate_valid_until)->timezone($store->timezone??'America/Sao_Paulo')->format('d/m/Y') }}@if($certificateExpired) <strong>· Vencido. Envie um novo certificado.</strong>@endif</p>
@else<p class="muted">Nenhum certificado enviado.</p>@endif
<form action="{{ route('fiscal.certificate.save',$store->id) }}" method="post" enctype="multipart/form-data" class="fields">@csrf<input type="hidden" name="settings_section" value="fiscal">
<label>Arquivo do certificado (.pfx ou .p12)<input type="file" name="certificate" accept=".pfx,.p12" required></label>
<label>Senha do certificado<input type="password" name="certificate_password" maxlength="200" autocomplete="new-password" required></label>
<p class="muted full">O arquivo e a senha são guardados criptografados e usados somente para assinar as notas desta loja. Se o certificado for de outro CNPJ, o envio é recusado.</p>
<div class="actions full"><button>Enviar certificado</button></div></form>
<h3>Teste de conexão com a SEFAZ</h3>
@if($fiscal?->last_status_check_at)<p class="{{ $fiscal->last_status_ok?'':'muted' }}">Último teste em {{ Illuminate\Support\Carbon::parse($fiscal->last_status_check_at)->timezone($store->timezone??'America/Sao_Paulo')->format('d/m/Y H:i') }}: {{ $fiscal->last_status_ok?'serviço em operação':'falhou' }}. {{ $fiscal->last_status_message }}</p>@endif
<form action="{{ route('fiscal.status',$store->id) }}" method="post" class="actions">@csrf<input type="hidden" name="settings_section" value="fiscal"><button class="secondary">Testar conexão e certificado</button></form>
<p class="actions"><a class="button secondary" href="{{ route('fiscal.documents.index',['store_id'=>$store->id]) }}">Ver notas emitidas</a></p>
