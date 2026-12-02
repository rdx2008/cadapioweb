# CadapioWeb

Plataforma de restaurantes em **Laravel 13 / PHP 8.4**, com múltiplas empresas na mesma instalação e implantação pelo Coolify.

## Estado desta entrega

Esta versão contém a fundação, o fluxo inicial de venda/produção web, o novo painel e recepção/ações iFood de teste, ainda para piloto assistido. O escopo completo está em `docs/escopo.md`; os recursos descritos no escopo não devem ser confundidos com recursos já implementados.

**Prioridade definida em 24/10/2026:** concluir os fluxos web primeiro. Android não é dependência da entrega web. **Em 02/11/2026 iniciou-se a fase do aplicativo do entregador pela API** (`/api/v1/courier`, autenticação por token Sanctum); o aplicativo Flutter ainda não existe. O backlog e o estado por módulo estão em `docs/status-web.md`.

### Implementado

- Login, logout, limitação de tentativas e perfis de superadmin, proprietário e freelancer.
- Novo visual responsivo de tenant/superadmin, indicadores completos do período, pausa rápida, busca de empresas e link compartilhável do cardápio.
- iFood: aplicativo centralizado de teste, segredo/token criptografados, vínculo exclusivo por loja feito pelo superadmin, consulta manual de situação e acompanhamento segregado pelo tenant. Testes com HTTP simulado.
- Recepção iFood de teste: eventos armazenados antes do ACK, deduplicação, importação segregada, recuperação de falhas e lista/detalhes no painel do tenant. O comando `ifood:sync` roda pelo scheduler a cada 30 segundos; novos recebimentos exigem ativação explícita por loja no superadmin e vêm desligados.
- Ações iFood de teste: solicitações persistidas de aceite, preparo, pronto, despacho próprio e cancelamento com motivos da API. Envios exigem ativação separada pelo superadmin, usam o comando `ifood:send-commands` e só são confirmados pelos eventos de retorno. Resultado ambíguo não dispara reenvio automático. Botão Sair fica no cabeçalho, independente da altura do menu lateral.
- Criação de empresas e usuários, lojas, produtos, disponibilidade e cardápio público.
- Checkout com preços calculados no servidor, snapshots dos itens e idempotência por loja.
- Pedidos, etapas de preparo, acompanhamento por link e registro manual auditado de recebimento.
- Módulo freelancer por empresa: ativação, encerramento seguro e preservação das corridas atribuídas.
- Cadastro global do motoboy, aprovação central, disponibilidade, check-in por GPS, fila FIFO e reserva exclusiva.
- Oferta aberta regional, aceite transacional, prevenção de atribuição incompatível entre empresas, coleta e conclusão.
- Cálculo por corrida, km ou taxa fixa; valores em centavos; extrato e confirmação de acerto externo.
- Configuração central da Evolution criptografada, instâncias segregadas, solicitação de QR e webhook protegido por segredo por conexão.
- Dockerfile, Compose com PostgreSQL, Redis, web, worker e scheduler, além de testes automatizados e CI.
- Edição de lojas e produtos, fotos locais com validação, pausa manual, horários semanais com virada de dia e fuso por loja.
- Grupos de adicionais obrigatórios/opcionais com limites, preços por unidade e preservação das escolhas na venda.
- Regiões de entrega com frete, pedido mínimo e revisão do total no servidor antes de confirmar; alterações de preço exigem nova revisão.
- Painel de pedidos com filtros, paginação, detalhes privados, cancelamento com motivo e atualização automática a cada 5 segundos com a página ativa. Som de novo pedido ativável pelo operador.
- Acompanhamento público com atualização automática e valores de cadastro informados em reais, sem cálculo financeiro em ponto flutuante no servidor.

### Limites explícitos

- Interface usa **Blade + CSS/JS** e consulta periódica de atualizações, sem Vue/Inertia ou WebSockets. Som precisa de interação do operador para ativação; abas suspensas pelo navegador não garantem recebimento de alertas.
- iFood recebe apenas pedidos explicitamente marcados como teste, em uma área separada. Aceite/preparo/pronto/despacho próprio/cancelamento estão implementados para teste e dependem de validação real; catálogo e operação de restaurantes reais não estão liberados. Configurar em **Superadmin → Integração iFood**; informar a chave somente no painel. Recebimento e ações têm ativações separadas. ACK é confirmação de leitura, não de aceite; `202` de comando também não confirma alteração de estado. Timeout, erro `5xx`, reinício durante envio e ausência de evento deixam resultado não confirmado e bloqueiam novas ações do pedido. Negociação, alteração de pedido/endereço, códigos de coleta/entrega e resolução assistida de comandos ambíguos ainda precisam ser concluídos antes da homologação. O piloto processa cinco eventos por ciclo e admite até 100 lojas por aplicativo. Pedidos de teste continuam fora do financeiro e das corridas freelancer.
- O módulo é ativado por empresa nesta entrega; seleção granular de lojas, múltiplos usuários com permissões por loja, bloqueios locais de entregador e tabelas de regras editáveis ainda precisam ser desenvolvidos.
- Painel web do motoboy serve ao piloto e exige renovar presença. **A API do entregador está pronta para o aplicativo, mas o aplicativo Android, a localização contínua e o envio de push ainda não existem**; o registro de dispositivo apenas guarda o token de push, sem provedor configurado. Não lançar operação autônoma com celular bloqueado usando o painel web.
- **WABA ainda é solicitação pendente**, sem Embedded Signup ou envio oficial. A conexão QR possui testes com HTTP simulado, mas exige homologação na versão do servidor Evolution. Verificação automática do número efetivamente pareado, desconexão/migração e mensagens transacionais/campanhas estão pendentes.
- Pagamento é presencial/manual. Não há integração real com gateway, Pix dinâmico, estorno ou repasse ao freelancer.
- Quilometragem de rota e cotação por corrida são informadas pela loja; ainda não há provedor de rotas. Não usamos distância em linha reta para calcular remuneração.
- Cobertura do checkout usa regiões/bairros selecionados pelo cliente, sem conferir geograficamente o endereço. A loja deve conferir endereço e região antes do aceite. Busca de motoboy usa raio geográfico de 3 km, ampliável a 5 km; check-in usa 150 m.
- Horários admitem um intervalo por dia, inclusive virada de meia-noite; feriados e múltiplos intervalos ficam pendentes. Produtos iguais no mesmo carrinho compartilham as mesmas escolhas de adicionais; variações, linhas independentes e combos ficam pendentes.
- Mesas/comandas, estoque/ficha técnica, caixa completo, marketplaces, CRM/fidelidade, IA, impressão e cobrança SaaS permanecem no backlog.
- Ocorrências após coleta, compensações de cancelamento e prova de entrega por código precisam de módulo próprio antes do uso comercial amplo. Nesta versão, entregador confirma conclusão e recebimento manualmente; não há autenticação do cliente na entrega.
- CI inclui testes e build de imagem; build Docker/Coolify e concorrência em PostgreSQL precisam ser confirmados no ambiente de CI/homologação. Teste sequencial de dois aceites não substitui teste concorrente com múltiplos processos.

## Desenvolvimento local

Requisitos: PHP 8.4 com SQLite, mbstring, intl, curl, fileinfo e zip; Composer 2. Para esta interface não é necessário build Node.

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan app:admin admin@suaempresa.com
php artisan serve
```

O comando solicita uma senha com pelo menos 12 caracteres. Não existem senhas padrão de produção. Crie tenants no painel `/admin`, entre como proprietário, cadastre a loja e publique produtos. Em **Configurar loja**, cadastre regiões e fretes: sem região ativa, o cardápio oferece somente retirada. Edite produtos para adicionar fotos e grupos/opções. Cadastro freelancer: `/entregadores/cadastro`.

Em outro terminal, executar `php artisan schedule:work` para processar expirações e avançar o despacho a cada dez segundos. Sem scheduler, a oferta vence, mas o próximo despacho não avança sozinho.

```sh
php artisan test --compact
node --test tests/browser/web-sales.test.cjs
php artisan view:cache
php artisan route:cache
```

## Instalação no Coolify

1. Criar recurso a partir do repositório Git e selecionar Docker Compose (`compose.yaml`).
2. Carregar o Compose no Coolify. Ele gera e persiste `SERVICE_REALBASE64_APPKEY`, `SERVICE_PASSWORD_POSTGRES` e `SERVICE_PASSWORD_REDIS`; o Compose distribui os mesmos valores entre web, worker, scheduler e banco/Redis. Os dados fixos de banco, usuário e hosts já estão definidos. Configurar os IPs/CIDRs reais do proxy em `TRUSTED_PROXIES` conforme a rede utilizada.
3. A chave Laravel é `base64:` mais os 32 bytes codificados em Base64 de `SERVICE_REALBASE64_APPKEY`. Não usar `SERVICE_BASE64_64` para isso: esse gerador tem outro formato/tamanho. Em instalação existente, preservar `APP_KEY`, `DB_PASSWORD` e `REDIS_PASSWORD` originais nas variáveis do recurso; esses overrides têm precedência e não devem ser apagados ao atualizar. Não gerar nova chave a cada deploy.
4. Associar domínio HTTPS ao serviço `web`, porta interna **8080**. Banco e Redis ficam sem portas públicas.
   `APP_URL` usa automaticamente `SERVICE_URL_WEB_8080`, que acompanha a configuração de domínio no Coolify. Um `APP_URL` configurado manualmente continua tendo precedência: atualizar/remover apenas esse override se desejar acompanhar o domínio automaticamente. É necessário configurar DNS/HTTPS ou o wildcard do servidor para ter uma URL utilizável; o Compose não cria seu domínio externo.
5. A inicialização dos containers verifica a chave e executa as migrações automaticamente antes de iniciar web, worker e scheduler. Uma trava de sessão no PostgreSQL serializa essa etapa entre os três processos; não há migrações simultâneas. Depois da primeira subida, executar no terminal do serviço web somente `php artisan app:admin seu@email.com`. Se sua infraestrutura já controla migrações separadamente, configurar `RUN_MIGRATIONS=false` e executar `php artisan migrate --force` antes de liberar os serviços.
6. Executar `php artisan optimize` quando o ambiente estiver configurado. Reiniciar workers e scheduler em atualizações de código.
7. Confirmar `/up`, acesso, criação de loja, checkout e execução de `dispatch:tick`. A rota `/up` confirma o processo web; monitoramento de banco, scheduler e filas deve ser adicional.
8. Configurar backup externo do PostgreSQL, volume `app_storage`, segredos e Evolution. Executar teste real de restauração antes de receber dados comerciais.

Web, worker e scheduler compartilham código e banco. Redis está disponível para evolução, mas esta versão usa drivers de sessão/cache/fila em banco, explicitamente configurados no Compose. Evolution pode ser servidor externo ou outro recurso Coolify; sua instalação não está embutida neste Compose. Cadastrar URL HTTPS e chave no superadmin.

Para restaurar: criar ambiente isolado com a mesma versão, restaurar PostgreSQL e arquivos, fornecer a **mesma APP_KEY**, conferir conexões externas com envios desativados e só depois direcionar o domínio. Voltar uma imagem não desfaz migrações automaticamente.

**Atualização da entrega web:** com `RUN_MIGRATIONS=true` (padrão), o container executa `php artisan migrate --force` antes de iniciar. A migração acrescenta configurações, adicionais e snapshots sem apagar pedidos existentes. Lojas existentes precisam cadastrar regiões para reabilitar entrega no cardápio; retirada permanece disponível. Revisões do checkout expiram em 15 minutos e ficam na sessão do navegador. Fotos são servidas por rota pública própria a partir do storage, sem exigir `storage:link`.

**Diagnóstico de inicialização:** o arquivo Deployment Logs confirma build e criação dos containers; a causa de um reinício aparece nos Runtime Logs do serviço afetado. As mensagens `[startup]` identificam chave inválida, domínio ausente e falha de preparação do banco, sem imprimir a chave. Se o Coolify não disponibilizar `SERVICE_URL_WEB_8080`, o Compose também aceita `SERVICE_URL_WEB`; configure `APP_URL` explicitamente quando o recurso não fornecer nenhum deles. `http://localhost` é apenas uma URL interna de contingência, não o domínio público da loja. Não altere senhas nem apague volumes para tratar erro de URL.

## Próximos marcos

1. Homologar imagem Coolify, concorrência real no PostgreSQL e instalação limpa.
   Prioridade adicionada: validar recepção e ações com loja iFood de teste, completar negociações, coleta/entrega e tratamento assistido de incertezas, antes de catálogo e produção. Sequência e aceite em `docs/escopo.md`, seção 16.1.
2. Evoluir fluxo de ocorrências, segurança/comprovação de entrega, tabela de tarifas editável e configuração de despacho.
3. Completar o painel web do entregador, atualização de presença com página ativa, ofertas e acertos validados em duas lojas e três entregadores. Em seguida, construir o aplicativo Flutter sobre a API do entregador (localização em primeiro plano, push e fila offline com chave idempotente).
4. Homologar Evolution QR e implementar onboarding WABA e outbox de mensagens.
5. Homologar a emissão de NFC-e com a SEFAZ do estado de uma loja piloto e acompanhar a reforma tributária; implementar gateway e os módulos operacionais restantes em fases.

## Cardápio e entrega por raio

Em Lojas → Configurar loja, enviar logo e capa, localizar o endereço da loja e salvar. O cardápio público tem categorias, busca, produtos/adicionais em diálogo e sacola responsiva. O cliente vê frete com ícone animado; as tarifas do motoboy freelancer são internas.

Para geocodificação, criar uma chave no Geoapify e definir `GEOAPIFY_API_KEY` nas variáveis do Coolify antes do redeploy. O Compose repassa a chave ao servidor. Em Entrega e frete do cliente, escolher bairros/regiões ou raio. Por bairro, cadastrar bairro, cidade, UF e tarifa; o sistema identifica os dados no endereço localizado. Por raio, escolher frete fixo, faixas ou base + quilômetro. Fixo e quilômetro exigem alcance máximo; faixas usam o limite da maior faixa ativa. O raio é em linha reta, não distância de rota. O cliente começa pelo CEP obrigatório: ViaCEP preenche rua/bairro/cidade/UF, depois pede número e complemento. Os campos de endereço ficam ocultos até a busca; CEP genérico ou indisponibilidade permite completar manualmente. ViaCEP não exige chave; Geoapify continua validando a localização com número antes do frete. O cliente confirma o endereço, sem escolher bairro ou faixa. Bairros antigos precisam de cidade e UF para entrar no cálculo automático.

O plano gratuito do Geoapify tem quota e exige atribuição: consultar [preços e condições](https://www.geoapify.com/pricing/). O app usa cache criptografado de 24 horas, limite global de consultas e orçamento padrão `GEOCODING_DAILY_LIMIT=2800`. Conferir consumo da conta e ajustar ao plano contratado. Chave nunca deve ser enviada ao navegador. Sem chave ou em falha da API, a entrega automática não aprova endereços; a retirada permanece disponível. Validar endereços reais e posição da loja antes do piloto.

## API do entregador (base do aplicativo Android)

Rotas em `routes/api.php`, prefixo `/api/v1/courier`, respostas sempre em JSON com `Cache-Control: private, no-store`. Autenticação por token pessoal (Laravel Sanctum) enviado em `Authorization: Bearer`. Somente contas com perfil `courier` e acesso habilitado obtêm token; sair ou redefinir a senha revoga os tokens e os dispositivos registrados.

| Método | Rota | Função |
|---|---|---|
| POST | `/login` | `email`, `password`, `device_name` → token, perfil, presença e intervalos (heartbeat 30 s, presença 90 s, check-in 150 m, precisão 50 m) |
| POST | `/logout` · GET `/me` · PUT `/devices` | Encerrar sessão do dispositivo; perfil e presença; registrar token de push (`platform`, `push_token`, `app_version`) |
| GET | `/stores` · `/board` | Lojas com módulo ativo para check-in; ofertas, corridas, tentativas e presença (`code`, `label`, `renew`, fila) |
| POST | `/heartbeat` · `/presence` · `/offline` | Mesmas regras do painel web: heartbeat só renova presença válida ou corrida ativa (409 quando suspensa); `presence` confirma disponibilidade com `store_id` opcional |
| POST | `/offers/{id}/accept` · `/decline` | Aceite único e recusa com reposicionamento na fila |
| GET/POST | `/rides/{id}` · `/rides/{id}/progress` | Detalhe com ocorrências e tentativas; `status` `collected`/`completed`, `expected_round`, `delivery_code`, `received_by`, `photo` (multipart). Reenviar a mesma etapa já aplicada responde 200 sem efeito, para retentativas offline |
| POST | `/rides/{id}/return` · `/rides/{id}/incidents` | Retorno à loja e ocorrências com `request_key` idempotente |
| GET | `/statement` | Extrato próprio por período (`start`, `end`, `timezone`, `store_id`, `settlement`, `page`) com totais |

O envio de push ainda não está ligado a nenhum provedor: o aplicativo deve consultar `/board` para a lista válida de ofertas. Testes em `tests/Feature/CourierApiTest.php`.

## Nota fiscal (NFC-e)

Emissão direta na SEFAZ do estado da loja, sem provedor pago, usando as bibliotecas de código aberto `nfephp-org/sped-nfe` e `sped-da`. O sistema monta, assina e transmite a nota; **a tributação é responsabilidade de cada loja com o seu contador**. Nada fiscal é preenchido por padrão além de valores neutros editáveis.

- **Configuração por loja** (Configurações da loja, seção Nota fiscal): ambiente (homologação ou produção), emissão manual ou automática, razão social, CNPJ, inscrição estadual, regime tributário, endereço com código IBGE, CSC e seu ID, série e numeração, e o padrão fiscal dos produtos (NCM, CFOP, origem, CSOSN/CST de ICMS, CST e alíquotas de PIS e COFINS, unidade). Cada produto pode sobrepor qualquer campo em Dados fiscais.
- **Certificado digital A1** enviado pelo lojista (.pfx ou .p12). Arquivo e senha ficam criptografados; o CSC também. O CNPJ do certificado precisa ter a mesma raiz do CNPJ da loja e a validade é conferida. Há botão de teste de conexão com a SEFAZ.
- **Emissão**: manual pelo pedido (CPF ou CNPJ opcional na nota) ou automática para pedidos pagos criados depois da ativação, pelo comando `fiscal:process` do scheduler a cada 30 segundos. Cada pedido tem no máximo uma nota ativa. Estados: aguardando envio, aguardando a SEFAZ, autorizada, rejeitada, denegada e cancelada.
- **Segurança contra duplicidade**: o número é reservado antes do envio. Se a resposta da SEFAZ se perder, o sistema consulta a chave de acesso antes de qualquer reenvio e só reenvia o mesmo XML assinado quando a nota não consta na SEFAZ. Nota rejeitada mantém o número e pode ser reenviada depois da correção.
- **Depois da emissão**: XML autorizado para baixar, DANFCE em PDF (80 mm) com QR Code, histórico de eventos e cancelamento com motivo, dentro do prazo aceito pela SEFAZ.
- **Valores**: desconto e taxa de entrega são rateados entre os itens, em centavos, para a soma fechar com o total do pedido. A taxa de entrega vai como outras despesas acessórias.

Limites desta entrega: layout NFC-e 4.00 (`FISCAL_SCHEMA=PL_009_V4`), sem os grupos de IBS e CBS da reforma tributária; sem contingência offline; sem inutilização de numeração; sem emissão consolidada de comanda com vários pedidos; forma de pagamento em cartão sai como "outros", sem separar crédito e débito; indicador de presença sempre presencial, sem endereço do destinatário nas entregas. **Nenhuma emissão em produção deve ser liberada antes de uma homologação real com a SEFAZ do estado e a validação do contador.** A imagem Docker ganhou a extensão `soap` e a configuração `docker/openssl-legacy.cnf`, que permite abrir certificados A1 antigos no OpenSSL 3; esse build ainda não foi executado.

## WhatsApp: conexão da loja (fase 1)

Conexão por QR Code pelo servidor Evolution central (versão 2.3.7 informada pelo administrador). O superadmin cadastra URL e chave em WhatsApp central e pode **testar o servidor** com um botão. O lojista conecta cada loja em Dashboard, WhatsApp da loja.

- **QR com acompanhamento ao vivo**: a página de conexão se atualiza sozinha a cada poucos segundos e renova o QR a cada 40 segundos, sem recarregar. O QR só é exibido se vier do servidor como imagem PNG válida.
- **Número conferido**: depois da leitura, o sistema consulta a conta que realmente conectou. Se o número for diferente do informado, a conexão fica como **número diferente** e não é aceita. A variação do nono dígito dos celulares brasileiros é tolerada.
- **Desconectar e reconectar**: encerra a sessão no servidor, com confirmação. Trocar o número só é permitido com a conexão desconectada; uma conexão lida com número errado é encerrada antes do novo pedido.
- **Quedas de sessão**: o servidor avisa por webhook e o comando `whatsapp:reconcile`, a cada minuto, confere o estado de todas as conexões. A queda gera um aviso no painel do proprietário com atalho para reconectar e fica no histórico da conexão. Se o servidor não responde, o estado guardado não muda.
- **Estados**: aguardando conexão, aguardando a leitura do QR Code, conectado, desconectado e número diferente do informado.

Ainda não existem envio nem recebimento de mensagens, avisos de pedido, caixa de entrada, modelos nem o modo oficial WABA; são as próximas fases. Os formatos de resposta da Evolution v2 foram implementados de forma tolerante, mas **não foram conferidos contra o servidor real nem contra a documentação oficial** (as páginas de documentação não puderam ser lidas nesta sessão). Valide o fluxo completo com um número de teste antes de liberar às lojas.

## WhatsApp: avisos de pedido (fase 2)

Cada loja conectada pode enviar avisos do pedido pelo próprio número. Configuração em Dashboard, WhatsApp da loja, Avisos de pedido, e lista de envios em Mensagens enviadas.

- **Consentimento**: o checkout do cardápio mostra a opção de receber avisos pelo WhatsApp somente quando a loja está conectada com os avisos ligados. A opção vem marcada e o texto explica que o telefone é usado só para isso. No PDV a opção vem desmarcada e o operador marca quando o cliente aceita. A escolha e o horário ficam no pedido; sem consentimento nada é enviado. **Peça validação jurídica do texto e da opção pré-marcada antes de divulgar.**
- **Avisos**: pedido recebido, aceito, pronto para retirada (somente retirada), saiu para entrega (quando o motoboy confirma a coleta) e cancelado. Pedidos de salão não recebem avisos. Cada aviso pode ser ligado ou desligado e ter o texto editado com as variáveis cliente, loja, pedido, total e link. O motivo do cancelamento interno nunca vai na mensagem.
- **Fila segura**: um aviso por pedido e evento, nunca repetido. Envio pelo comando `whatsapp:send` a cada 10 segundos, com limite de 20 por minuto por empresa para uma loja não atrasar as outras. Falha temporária tenta de novo com espera crescente, até 5 vezes. Recusa do WhatsApp, como número sem WhatsApp, encerra na hora. Com a loja desconectada o aviso espera até 2 horas e depois é descartado. Envio sem confirmação após 5 minutos fica como falha de resultado incerto e só é reenviado manualmente, para não duplicar.
- **Acompanhamento**: o servidor informa entregue e lida por webhook; o estado só avança. Mensagens com falha têm botão Reenviar.

Ainda não existem recebimento de mensagens, descadastro por resposta do cliente, caixa de entrada, modelos oficiais nem o modo WABA (fases 3 e 4). Os campos de envio e de confirmação da Evolution 2.3.7 não foram conferidos contra o servidor real: teste com um número seu antes de liberar às lojas.

## WhatsApp: atendimento humano (fase 3)

Caixa de entrada em Atendimento WhatsApp, para o proprietário e para operadores de loja. Operadores veem somente as conversas das lojas a que têm acesso; cozinha, garçom e outras empresas não entram.

- **Recebimento**: o servidor entrega as mensagens por webhook e cada uma é guardada uma única vez. Entram conversas individuais de texto; imagem, áudio, vídeo e documento aparecem como um marcador, sem baixar o arquivo. Grupos e status são ignorados. Mensagens digitadas no celular da loja entram na conversa já existente, mas nunca criam conversa nova, para os avisos automáticos não lotarem a caixa.
- **Atendimento**: cada conversa é nova, em atendimento ou resolvida. O atendente assume, responde pelo painel, transfere para outro atendente com acesso à loja e marca como resolvida. Se o cliente escreve de novo, a conversa volta para a lista. O histórico mostra quem assumiu, transferiu ou resolveu.
- **Respostas**: um envio por clique, mesmo com clique duplo ou repetição da requisição. Falhas mostram o motivo e podem ser reenviadas à mão. Sem conexão, o histórico continua legível e o envio fica bloqueado. Limite de 30 respostas por minuto por empresa. Entregue e lida aparecem pelos recibos do servidor.
- **Contexto**: ao lado da conversa, os últimos pedidos do cliente na loja, encontrados pelo telefone mesmo com máscara ou com a variação do nono dígito.
- **Atualização ao vivo**: a lista e a conversa se atualizam sozinhas com a página aberta, e o título da aba mostra o total de não lidas.
- **Parar os avisos**: o cliente que escreve PARAR (ou PARE, STOP, SAIR, DESCADASTRAR) deixa de receber avisos automáticos, recebe a confirmação e o fato fica registrado na conversa. VOLTAR reativa. Só a mensagem inteira conta, para frases comuns não descadastrarem sem querer. Respostas manuais continuam possíveis.

Limites: não há envio de imagens ou arquivos, respostas rápidas, notificação sonora, atribuição automática, nem pesquisa dentro das mensagens. Contatos que aparecem com identificador interno do WhatsApp em vez de telefone ainda não são tratados. Os formatos do webhook de mensagens da Evolution 2.3.7 foram implementados de forma tolerante e precisam de teste com um número real.

## Recuperação de senha

Login inclui “Esqueci minha senha”. Links de uso único expiram em 60 minutos; senha nova exige ao menos 12 caracteres. Após a troca, sessões em banco são encerradas e o token de lembrar acesso é renovado. E-mail em português usa APP_URL como origem, nunca o Host informado pelo visitante. Resposta de solicitação não revela contas existentes. Drivers log/array não enviam mensagens de recuperação, evitando registrar links de senha nos logs.

No Coolify, configurar MAIL_MAILER=smtp, MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS e MAIL_FROM_NAME. MAIL_SCHEME=smtp usa STARTTLS quando oferecido; smtps pode ser usado quando exigido pelo provedor. Manter APP_URL com o endereço HTTPS correto e remetente autorizado pelo provedor. Compose repassa as variáveis; fazer redeploy após configurar. Testes locais usam notificações simuladas, sem envio real. Validar recebimento e spam antes de liberar recuperação aos clientes.
## Equipe e acessos por loja

Proprietário acessa Equipe e acessos para criar pessoas, selecionar lojas e definir Operação ou Cozinha. Senha inicial tem pelo menos 12 caracteres e deve ser compartilhada privadamente; não é enviada nem exibida depois. Usuários entram pelo login normal e são direcionados a /operation. Operação atende pedidos e registra pagamentos manuais; Cozinha só vê itens/situação e atualiza preparo/pronto, sem contato ou valores. Configurações, produtos, equipe, relatórios financeiros, despacho/acertos e integrações permanecem com o proprietário.

Alterações de perfil, lojas ou bloqueio encerram sessões em banco e exigem nova entrada. Servidor revalida os vínculos em cada ação e não permite acessar lojas de outra empresa. Proprietários existentes permanecem com acesso integral ao próprio tenant; não são transformados em equipe. Contas bloqueadas não são reativadas por recuperação de senha. Migração automática do Compose acrescenta os campos e vínculos, sem apagar pedidos ou contas.