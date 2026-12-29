#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Preenche as datas dos Termos e da Privacidade no dia da publicação.

  python3 ferramentas/datas.py 30/12/2026
      Só os Termos: a data do topo, a da cláusula 7.8 e a de 30 dias depois.

  python3 ferramentas/datas.py 30/12/2026 --privacidade
      Também a Privacidade. SÓ DEPOIS de o Fellipe enviar a pergunta à
      Anthropic: o texto diz que a inclusão das cláusulas está sendo pedida.
      Os Termos já datados ficam como estão (saíram em 29/12/2026). O texto novo
      espera em ferramentas/privacidade-nova/index.html.

Se a Privacidade não for junto, devolva-a ao texto que está no ar antes de
subir (guarde o novo primeiro): a trava do deploy.sh não deixa ir com marcador.
Só muda arquivos desta pasta; não publica nada.
"""
import datetime, os, sys
os.chdir(os.path.join(os.path.dirname(os.path.abspath(__file__)),'..'))
MES='janeiro fevereiro março abril maio junho julho agosto setembro outubro novembro dezembro'.split()
a=[x for x in sys.argv[1:] if x!='--privacidade']
if len(a)!=1: sys.exit(__doc__)
d=datetime.datetime.strptime(a[0],'%d/%m/%Y').date()
esc=lambda d: ('1º' if d.day==1 else str(d.day))+' de '+MES[d.month-1]+' de '+str(d.year)
hoje,mais=esc(d),esc(d+datetime.timedelta(days=30))
alvos=([('termos/index.html',2,1)] if '{DATA ' in open('termos/index.html',encoding='utf-8').read() else [])+([('privacidade/index.html',1,0)] if '--privacidade' in sys.argv else [])
novos=[]
for f,n,m in alvos:
    t=open(f,encoding='utf-8').read()
    assert (t.count('{DATA DA PUBLICAÇÃO}'),t.count('{DATA DA PUBLICAÇÃO + 30 DIAS}'))==(n,m),f+': marcadores não são os esperados'
    novos.append((f,t.replace('{DATA DA PUBLICAÇÃO + 30 DIAS}',mais).replace('{DATA DA PUBLICAÇÃO}',hoje)))
for f,t in novos: open(f,'w',encoding='utf-8').write(t); print(f,'·',hoje,'·',mais)
