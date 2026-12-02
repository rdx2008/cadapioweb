# Histórico do CadapioWeb

## 2026-12-02 — WhatsApp fase 3: atendimento humano

- Caixa de entrada com conversas por loja, resposta, assumir, transferir, resolver e reabrir.
- Recebimento de mensagens por webhook sem duplicidade e recibos de entrega nas respostas.
- Contexto de pedidos do cliente e atualização ao vivo.
- Descadastro e reativação dos avisos automáticos pelo próprio cliente.

## 2026-12-02 — WhatsApp fase 2: avisos de pedido

- Consentimento por pedido no checkout e no PDV; cinco avisos com texto editável por loja.
- Fila de envio sem duplicidade, com limite por empresa, nova tentativa, descarte de aviso velho e recibos de entrega e leitura.
- Lista de mensagens com filtros e reenvio manual; comando agendado `whatsapp:send`.

## 2026-12-01 — WhatsApp fase 1: conexão confiável

- Página de conexão com QR que se renova e estado ao vivo; conferência do número conectado; desconectar e trocar número com regras.
- Webhook de estado e QR, conferência periódica das conexões, histórico e aviso de queda no painel.
- Teste do servidor Evolution no admin.

## 2026-12-01 — NFC-e direta na SEFAZ

- Dados fiscais por loja, certificado A1 e CSC criptografados, padrão fiscal por loja com sobreposição por produto.
- Emissão manual ou automática de NFC-e 4.00, com número reservado, consulta antes de reenviar, nova tentativa, cancelamento, XML e DANFCE.
- Painel Notas fiscais, painel no pedido, teste de conexão com a SEFAZ e comando agendado `fiscal:process`.
- Imagem Docker com extensão `soap` e OpenSSL legado para certificados antigos.
- Itens do pedido passam a guardar o produto de origem.

## 2026-11-02 — API do entregador para o aplicativo Android

- Laravel Sanctum com token por dispositivo; login restrito a entregadores habilitados; sair e redefinição de senha revogam tokens e dispositivos.
- Rotas `/api/v1/courier`: perfil, lojas, painel com presença codificada, heartbeat, presença, offline, aceite/recusa, detalhe e avanço de corrida, retorno, ocorrências, extrato e registro de dispositivo para push.
- Regras de presença, fila e conclusão extraídas para serviços compartilhados entre painel web e API; retentativas idempotentes de etapa pela API.
- Aplicativo Flutter e provedor de push continuam pendentes.
- Limites de requisições com contador próprio por rota: a atualização automática dos painéis (pedidos, cozinha, alertas, iFood, operação, entregador, acompanhamento do cliente) não consome mais o limite das ações do mesmo usuário ou endereço.

## 2026-10-24 — Fundação funcional

### Segunda entrega — venda e produção web

- Edição de catálogo, fotos, horários semanais e pausa de loja.
- Adicionais obrigatórios/opcionais com preços preservados no pedido.
- Regiões/frete, pedido mínimo e revisão do checkout antes da confirmação.
- Filtros, detalhes privados e atualização automática de pedidos e acompanhamento.
- Cancelamento com motivo e entrada monetária em reais.
- Android permanece adiado.

- Implementação inicial Laravel multitenant, catálogo, pedidos, produção e módulo freelancer.
- Evolution central com provisionamento QR e configuração isolada por loja.
- Pacote Coolify e testes de regras críticas.
- Recursos pendentes e limites descritos no README e escopo em docs/escopo.md.
