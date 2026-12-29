#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Bloco da Leda, a assistente de IA, guardado. NÃO sobe com o preço novo.

  python3 ferramentas/blocos-a-parte.py leda

O nome mudou de Dora para Leda em 29/12/2026, por decisão do Fellipe. Só usar
quando ela estiver aberta aos clientes, os textos do jurídico estiverem prontos
com o nome novo e o Fellipe der o ok na sessão do site.

Ainda não está aqui: a linha da IA na comparação (R$ 444) e o total de
R$ 1.700, com a nota que a acompanha. Entram no mesmo dia.
Só muda arquivos desta pasta; se um texto não for encontrado, para e avisa.
"""
import json, os, re, sys
os.chdir(os.path.join(os.path.dirname(os.path.abspath(__file__)),'..'))

def rd(p): return open(p,encoding='utf-8').read()
def wr(p,t): open(p,'w',encoding='utf-8').write(t)
def tr(t,a,b,n=1):
    assert t.count(a)==n,(t.count(a),a[:90]); return t.replace(a,b)
def dic(t,sai,entra):
    i=t.index('const DIC_EN=')+13; d,f=json.JSONDecoder().raw_decode(t[i:]); bruto=t[i:i+f]
    for k in sai:
        par=json.dumps(k,ensure_ascii=False)+':'+json.dumps(d[k],ensure_ascii=False)
        assert bruto.count(par)==1,(k,bruto.count(par))
        bruto=bruto.replace(par+',','') if par+',' in bruto else bruto.replace(','+par,'')
    novo=''.join(json.dumps(k,ensure_ascii=False)+':'+json.dumps(v,ensure_ascii=False)+',' for k,v in entra.items() if k not in d)
    bruto='{'+novo+bruto[1:]; json.loads(bruto)
    return t[:i]+bruto+t[i+f:]
# A sigla, fechada pelo Fellipe em 29/12: quem vê lê as letras do nome em negrito;
# o leitor de tela lê a frase inteira, porque a versão com letras fica fora dele.
def sigla(classe,frase,letras):
    return ('<p class="ia-sigla'+classe+'"><span class="ia-ouve">'+frase+'</span><span aria-hidden="true">'
            +re.sub(r'\*(\w)\*',r'<b>\1</b>',letras)+'</span></p>')
SIGLA_PT=('Assistente digital de controle estratégico','*A*ssistente *D*igital de contro*L*e *E*stratégico')
SIGLA_EN=('Digital assistant for executive control','*D*igital *A*ssistant for *E*xecutive contro*L*')
CSS_SIGLA='''.ia-sigla{position:relative;font-size:16px;line-height:1.5;color:#bbb;margin:0 0 18px}
.ia-sigla b{color:#fff;font-weight:800}
.ia-ouve{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
'''
LEDA=r"""t=rd('index.html')
t=tr(t,'<div class="t">A operação inteira, <span>ligada</span></div>\n     <div class="sub">As quatro áreas avulsas somam R$ 686/mês. Juntas, num sistema só, R$ 479.</div>',
 '<div class="t">Completo, <span>com a Leda</span></div>\n     <div class="sub" style="max-width:560px">As quatro áreas ligadas e a Leda, a assistente que responde com os números da sua casa. Ela prepara o próximo passo, e nada é gravado sem você aprovar.</div>\n     <div class="sub">As quatro áreas avulsas somam R$ 686/mês. Juntas, com a Leda, R$ 479.</div>')
t=tr(t,'Sistema completo, <span>com tudo ligado</span>','Sistema completo, <span>com a Leda</span>')
i=t.index('    <div class="cadeia rv d1"><div class="cad-flow"><span>Previsão</span>'); j=t.index('\n',i)
t=t[:i]+'    <div class="cadeia rv d1"><div class="cad-flow"><span>Fatura</span><b>&rarr;</b><span>Lançamento</span></div><p><strong>Fotografe, confira, salve.</strong> Você fotografa a nota, o Dext preenche e você confere antes de salvar.</p></div>'+t[j:]
q=['“Por que a semana vendeu bem e sobrou pouco?”','“O que preciso comprar para sexta?”','“Quem está de férias em janeiro?”']
PEQ='As respostas são geradas por inteligência artificial e podem conter erros. Confira antes de decidir.'
b='''   <!-- Bloco da Leda · texto aprovado em 26/12/2026. Só entra com a abertura automática no Completo no ar. -->
   <div id="leda">
    <div class="sec-head rv" style="max-width:820px;margin-top:64px">
     <div class="kicker">Leda</div>
     '''+sigla(' so-pt',*SIGLA_PT)+'''
     '''+sigla(' so-en',*SIGLA_EN)+'''
     <h2 class="sec-title rv">Pergunte à sua casa.</h2>
     <p class="sec-sub rv">A Leda consulta os dados do seu restaurante e responde.</p>
    </div>
    <div class="acessos">
'''+''.join(f'     <div class="ac rv"><div class="sees">{x}</div></div>\n' for x in q)+'''    </div>
    <div class="cards3" style="margin-top:14px;grid-template-columns:repeat(auto-fit,minmax(260px,1fr))">
     <div class="vantg rv"><h4>Ela propõe, você aprova.</h4><p>Uma tarefa, uma conta a pagar, uma reserva.</p></div>
     <div class="vantg rv d1"><h4>Cada um vê o que pode.</h4><p>A Leda respeita o acesso de quem pergunta.</p></div>
    </div>
    <p class="plan-note rv" style="margin-top:18px">'''+PEQ+'''</p>
   </div>

'''
a='   <!-- Bloco 4 · gestor de tarefas -->'; t=tr(t,a,b+a)
F=[('A Leda decide sozinha?','Não. Ela propõe e você aprova.','Does Leda decide on her own?','No. She suggests and you approve.'),
('Ela pode errar?','Pode. Confira antes de decidir, principalmente em dinheiro, lei e imposto. Ela não substitui o contador nem o advogado.','Can she make mistakes?','Yes. Check before you decide, especially on money, law and tax. She does not replace your accountant or your lawyer.'),
('Para onde vão os dados?','A pergunta e os dados necessários para responder passam pela Anthropic, nos Estados Unidos. Eles não são usados para treinar modelos.','Where does the data go?','The question and the data needed to answer it go through Anthropic, in the United States. They are not used to train models.'),
('A Leda vem nas áreas avulsas?','Não. Ela faz parte do Completo, porque precisa das quatro áreas para responder bem.','Does Leda come with the separate areas?','No. She is part of the Complete plan, because she needs all four areas to answer well.')]
a='<p>Sim. Cada casa com o seu estoque, caixa e equipe, e uma tela com todas juntas.</p></details>\n'
t=tr(t,a,a+''.join(f'    <details class="grupo"><summary>{p}</summary><p>{r}</p></details>\n' for p,r,_,_ in F))
en={'Fatura':'Invoice','Lançamento':'Entry','Completo,':'Complete,','com a Leda':'with Leda','Leda':'Leda',
'As quatro áreas ligadas e a Leda, a assistente que responde com os números da sua casa. Ela prepara o próximo passo, e nada é gravado sem você aprovar.':'All four areas connected, plus Leda, the assistant who answers with your restaurant’s numbers. She prepares the next step, and nothing is saved without your approval.',
'As quatro áreas avulsas somam R$ 686/mês. Juntas, com a Leda, R$ 479.':'The four areas bought separately add up to R$ 686/month. Together, with Leda, R$ 479.',
'Fotografe, confira, salve.':'Snap it, check it, save it.','Você fotografa a nota, o Dext preenche e você confere antes de salvar.':'You photograph the invoice, Dext fills it in, and you check it before saving.',
'Pergunte à sua casa.':'Ask your restaurant.','A Leda consulta os dados do seu restaurante e responde.':'Leda looks at your restaurant’s data and answers.',
q[0]:'“Why did we sell well this week and keep so little?”',q[1]:'“What do I need to buy for Friday?”',q[2]:'“Who is on holiday in January?”',
'Ela propõe, você aprova.':'She suggests, you approve.','Uma tarefa, uma conta a pagar, uma reserva.':'A task, a bill to pay, a booking.',
'Cada um vê o que pode.':'Everyone sees only what they should.','A Leda respeita o acesso de quem pergunta.':'Leda follows the access of whoever is asking.',
PEQ:'Answers are generated by artificial intelligence and may contain mistakes. Check before you decide.'}
for p,r,pe,re_ in F: en[p]=pe; en[r]=re_
t=dic(t,['As quatro áreas avulsas somam R$ 686/mês. Juntas, num sistema só, R$ 479.','A compra parte do que a casa costuma vender.','O sistema olha a média do mesmo dia da semana, o que você tem em casa e o que já foi pedido. Daí sai a sugestão do que comprar e do que produzir. Você confere e decide.'],en)
t=tr(t,'/* Quanto custaria separado',CSS_SIGLA+'.so-en{display:none!important} html.en .so-en{display:block!important}\n/* Quanto custaria separado')
t=tr(t,"p.closest('.so-pt'))","p.closest('.so-pt')||p.closest('.so-en'))")
wr('index.html',t)
l=rd('luz/index.html')
l=tr(l,'ligados num sistema só. Avulsas','ligados num sistema só, com a Leda. Avulsas')
b=''' <!-- Leda · texto aprovado em 26/12/2026. Só entra com a abertura automática no Completo no ar. -->
 <section class="bloco" style="padding-top:20px" id="leda">
  <div class="wrap">
   <div class="eyebrow">Leda</div>
   '''+sigla('',*SIGLA_PT)+'''
   <h2>Pergunte à sua casa.</h2>
   <p class="lead" style="margin-top:14px">A Leda consulta os dados do seu restaurante e responde.</p>
   <div class="tres">
'''+''.join(f'    <div class="item"><p>{x}</p></div>\n' for x in q)+'''   </div>
   <p class="lead" style="margin-top:26px"><strong style="color:#fff">Ela propõe, você aprova.</strong> Uma tarefa, uma conta a pagar, uma reserva.</p>
   <p class="lead" style="margin-top:10px"><strong style="color:#fff">Cada um vê o que pode.</strong> A Leda respeita o acesso de quem pergunta.</p>
   <p style="margin-top:22px;font-size:13px;color:#9a9a9a">'''+PEQ+'''</p>
  </div>
 </section>

'''
a=' <section class="bloco claro" id="separado"'; l=tr(l,a,b+a); l=tr(l,'/* Quanto custaria separado',CSS_SIGLA+'/* Quanto custaria separado'); wr('luz/index.html',l)
"""

if __name__=='__main__':
    a=sys.argv[1:]
    if a==['leda']: exec(LEDA)
    else: sys.exit(__doc__)
    print('aplicado: leda')
