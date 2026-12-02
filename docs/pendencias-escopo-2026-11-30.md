# O que falta no escopo do CadapioWeb

**Revisão:** 30/11/2026  
**Referência:** `docs/escopo.md`, `docs/status-web.md` e funcionalidades registradas no histórico Git até `d6e4c48`.  
**Foco:** funcionalidades do produto. Deploy, DNS, credenciais e tarefas operacionais não contam como escopo faltante.

## Resumo

O CadapioWeb já tem uma base ampla de operação: múltiplos tenants, cardápio e checkout, pedidos, PDV, salão e comandas, cozinha, expedição, entregadores freelancers, pagamentos, caixa, compras, estoque, fichas técnicas, custos, financeiro e BI. Também avançou em CRM, cupons, promoções, avaliações, importação/exportação de catálogo, impressão e retomada da tela depois da expiração da sessão.

O trabalho agora é completar os módulos ainda parciais e transformar a base operacional em uma plataforma comercial que atenda várias empresas sem depender de configuração manual recorrente do superadmin.

### Entregas recentes que não devem ser listadas como pendentes

- Retomar pedido anterior como novo carrinho, revalidando catálogo e preços atuais.
- Horários semanais de venda por produto, validados também no checkout.
- Fechamento cego de caixa por turno, conforme política da loja.
- BI de vendas por produto, classificação ABC e exportação.
- Custos históricos de ingredientes por pedido e análise de vendas cobertas por custo.
- Inventário físico e reconciliação revisada de saldo.
- Promoções programadas, cupons, programa de indicação e recompensas.
- Histórico de clientes, sinais de recompra e acompanhamento pós-venda.
- Recorrências financeiras, parcelas e previsão de fluxo de contas.
- Publicação revisada em lote e exportação completa do cardápio.
- Impressão automática da cozinha por agente local.
- Expiração de sessão com retorno à mesma tela após novo login.

As entregas estão registradas no histórico do código. Isso não significa que toda integração externa ou cenário de produção esteja homologado.

## Pendências por prioridade

### 1. Cobrança e gestão comercial do SaaS — pendente

O cadastro e a administração de empresas e lojas já existem. Ainda falta completar a venda e a administração do próprio CadapioWeb:

- Planos comerciais com preço, período de teste, limites e módulos habilitados.
- Assinatura e cobrança da empresa separadas das cobranças dos consumidores das lojas.
- Inadimplência, carência, suspensão e reativação com histórico.
- Limites e consumo por tenant: lojas, usuários, armazenamento, mensagens e integrações.
- Tela para consultar plano, uso, cobrança e exportar dados.
- Onboarding comercial para a nova empresa configurar a loja e publicar o cardápio.

**Conclusão esperada:** criar e ativar um tenant pelo fluxo normal do produto, sem intervenção técnica recorrente do superadmin.

### 2. Onboarding, equipes e operação multiloja — parcial

O isolamento por empresa/loja e os painéis operacionais estão implementados. A experiência completa para uma rede ainda precisa ser fechada:

- Assistente inicial com etapas e indicação do que falta para começar a vender.
- Gestão central de várias lojas e marcas, incluindo comparação e navegação entre unidades.
- Catálogo compartilhado com preço, disponibilidade e publicação controlados por loja.
- Cozinha compartilhada por marcas, mantendo a origem do pedido e os relatórios individuais.
- Domínio/subdomínio por loja ou marca; domínio personalizado em etapa posterior.
- Convites, funções e permissões por empresa e loja com limites específicos.
- Exportação e encerramento de tenant conforme retenção e preservação de dados financeiros.

**Conclusão esperada:** uma empresa com várias unidades opera e compara lojas em uma conta, sem misturar dados com outros tenants.

### 3. CRM, fidelidade e marketing — parcial

Há base de clientes, histórico, cupons, promoções, indicação/recompensas e acompanhamento pós-venda. Ainda falta fechar o ciclo de relacionamento:

- Consentimento e preferências de contato registrados por cliente e canal.
- Segmentos por recência, frequência, valor, loja e categorias compradas.
- Um programa completo de pontos ou cashback: extrato, reserva, uso, expiração e reversão quando o pedido é cancelado.
- Automações de boas-vindas, pós-venda, aniversário e reativação com limites de frequência.
- Recuperação de carrinho somente quando houver identificação e autorização de contato.
- Campanhas com público, custo, resultado, descadastro e métricas de conversão.
- Atribuição de vendas por campanha com regras explícitas, sem tratar correlação como receita incremental.
- Regras de privacidade para analytics e mídia.

**Conclusão esperada:** o lojista cria uma ação para um público definido e mede envios, descadastros e pedidos associados.

### 4. WhatsApp: conexão e atendimento — parcial

Há trabalho de conexão/QR e configuração central Evolution, mas um produto de mensagens completo ainda requer:

- Provisionamento e reconciliação de instâncias por tenant sem expor segredo central.
- Ciclo de conexão, QR expirado, reconexão, desconexão e alerta de sessão caída.
- Onboarding oficial WABA/WhatsApp Cloud API e validação dos ativos e autorizações Meta.
- Webhooks autenticados, deduplicados e isolados por empresa/loja.
- Caixa de entrada para atendimento humano, transferência entre atendentes e histórico autorizado.
- Notificações de pedidos com status de envio/entrega/falha e retentativa segura.
- Templates, janela de atendimento, custos e regras do modo oficial.
- Consulta de catálogo, horários, entrega e andamento do pedido pelo canal.
- IA opcional somente com confirmação expressa antes de criar venda; sem autoridade para conceder desconto ou confirmar pagamento.

**Conclusão esperada:** cada loja conecta seu número e atende clientes sem risco de cruzar conversas ou duplicar mensagens.

### 5. Fiscal — pendente

Não considerar emissão fiscal concluída. O módulo depende de decisão por documento e jurisdição:

- Escolher os documentos prioritários (por exemplo, NFC-e/NF-e e/ou NFS-e) e estados/municípios.
- Definir integração direta ou provedor fiscal, custos, requisitos e apoio contábil.
- Cadastro fiscal da empresa, lojas e produtos, incluindo regime e regras necessárias.
- Certificado digital quando exigido, armazenamento seguro, validade e renovação.
- Emissão, consulta, cancelamento, XML/documento auxiliar e eventos.
- Tratamento de rejeição e indisponibilidade; contingência somente quando prevista e suportada.
- Distinguir comprovante de pedido de documento fiscal.

**Nota:** não se deve presumir uma API governamental única, gratuita e pronta para emissão em qualquer localidade. A escolha depende do documento e da jurisdição e precisa ser validada com contador e provedor/órgão competente.

### 6. Pagamentos e conciliação — parcial

Checkout, provedores priorizados, caixa, baixas, estornos locais e financeiro têm implementação. Ainda falta completar a visão financeira ponta a ponta:

- Conciliação automática da venda, taxa do provedor, valor líquido e crédito efetivamente recebido.
- Fluxos de pagamento parcial/múltiplo e estorno parcial com estados pendente/confirmado/falhou de ponta a ponta.
- Recuperação de pagamentos que chegam após expiração ou cancelamento, sem duplicar cobrança ou recebimento.
- Visão por loja, operador e turno; diferenças entre caixa, provedor e banco explícitas.
- Fiado opcional com limite, vencimento, recebimento e permissões, se mantido no produto.
- Adaptadores para adicionar provedores sem misturar regras específicas no checkout.

O financeiro atual não deve ser descrito como conciliação bancária automática ou DRE contábil.

### 7. Estoque avançado e operação entre lojas — parcial

Já existem insumos, movimentos, fichas técnicas, baixa ao iniciar preparo, compras, custos, inventário e simulação de margem. Permanecem itens avançados:

- Conversão de unidades e rendimento entre compra, preparo e consumo.
- Recebimento parcial de compras e atualização de custo por recebimento.
- Reservas e liberação antes do preparo; perdas e ajustes autorizados após consumo.
- CMV apurado por período com consumo, perdas e inventários, separado do CMV teórico.
- Lotes, validade, produção de semielaborados e transferência entre lojas.
- Indisponibilidade automática dos produtos afetados quando faltar insumo, se essa política for ativada.
- Divergências entre estoque teórico e inventário físico com investigação e responsável.

### 8. Entregadores e logística — parcial

O módulo web de freelancers, fila, despacho, expedição, retorno, comprovantes, acertos e mapa já está avançado. Permanecem:

- PWA/app do entregador com notificações mais confiáveis; app Android nativo foi adiado deliberadamente.
- Navegação, comprovação e operação em primeiro plano conforme permissões reais do dispositivo.
- Rastreamento durante corrida com avisos de precisão, conexão e atualização; posição expirada não pode aparecer como atual.
- Sugestões, agrupamento e otimização de rotas, como etapa avançada.
- Conectores de logística terceirizada após API, contrato e homologação do fornecedor.
- Acerto financeiro completo da corrida e reconciliação com valores recebidos/entregues, além dos registros existentes.

### 9. Relatórios e BI gerencial — parcial

Já há BI de vendas, produção, clientes, produtos/ABC, custos e financeiro. A consolidação de rede e resultado ainda requer:

- Comparação consolidada entre lojas, marcas, canal e modalidade com definições consistentes.
- Receita bruta/líquida, ticket médio, cancelamentos, taxas e descontos com regras explícitas.
- Margem de contribuição estimada por produto e canal, sem ocultar custos ausentes.
- Recompra e resultado de promoções/campanhas com atribuição prudente.
- Exportações e relatórios compartilháveis com permissão e filtros preservados.
- Resultado gerencial consolidado sem apresentá-lo como lucro contábil ou DRE oficial.

### 10. Marketplace — iFood em pausa

O conector de testes, polling e fluxo de eventos/pedidos foi desenvolvido e usado em testes. Por decisão do usuário, não é o próximo bloco. Para concluir o módulo para produção ainda faltariam, quando retomado:

- Homologação do aplicativo e dos módulos exigidos pelo iFood.
- Autorização e vínculo de lojas reais, com piloto assistido.
- Catálogo e disponibilidade conforme endpoints e regras homologados.
- Retentativas, falhas e reconciliação em produção.
- Validação real de cancelamento, pagamento, entrega e eventos.

Essa pausa não bloqueia o avanço do cardápio próprio e da operação dos tenants.

### 11. Qualidade transversal — contínua

Cada novo módulo precisa manter os critérios de aceite de `docs/escopo.md`, especialmente:

- Isolamento entre empresas em telas, consultas, arquivos, jobs, relatórios e eventos.
- Idempotência de checkout, webhooks, tarefas e movimentos financeiros/de estoque.
- Concorrência e auditoria nas ações que alteram pedidos, dinheiro e saldo.
- Recuperação após falha, retentativa segura e erro visível ao operador.
- Acessibilidade e uso responsivo para pessoas sem conhecimento técnico.
- Testes de contrato de provedores e homologação em dispositivos reais de impressão/pagamento.
- Backup e restauração comprovados e teste de carga antes de declarar metas de desempenho.

Esses critérios são trabalho contínuo de cada módulo, não um recurso isolado da navegação.

## Sequência recomendada

1. Fechar o **onboarding e ativação do tenant**, com checklist guiado de empresa, loja, endereço, cardápio, frete, pagamento e pedido de teste.
2. Completar o **SaaS comercial**, com planos, período de teste, cobrança e limites por empresa.
3. Terminar **CRM e fidelidade**, conectando consentimento, saldo/extrato de benefícios e automações simples.
4. Evoluir **WhatsApp**, começando por conexão confiável, notificações e atendimento humano antes de IA.
5. Definir e implementar o primeiro cenário **fiscal**, após decisão de documento, localidade e provedor.
6. Completar **conciliação financeira e estoque avançado** com base nos pilotos.
7. Consolidar **BI multiloja e campanhas**; depois avaliar rotas, app nativo e logística terceirizada.
8. Retomar **iFood** quando o usuário decidir, em uma trilha separada de homologação e produção.

## Fora do escopo imediato

Continuam adiados ou fora do lançamento inicial: app nativo Android/iOS, PDV offline completo, TEF amplo/certificações de hardware, otimização avançada de frota, ERP contábil/folha/RH, marketplace próprio, split financeiro e integração com todos os canais. Só entram mediante decisão explícita e escopo próprio.

## Como interpretar

Este mapa se baseia no escopo e nas entregas registradas no repositório. “Implementado” não significa homologado com terceiros nem validado em toda operação possível. Refinamentos, correções e testes de aceitação continuam durante cada etapa.
