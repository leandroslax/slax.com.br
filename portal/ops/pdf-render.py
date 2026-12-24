"""SLAX PDF renderer. Shared report payload only; no DB, network fetches or file URLs."""
import io,json,sys,html
from reportlab.platypus import SimpleDocTemplate,Paragraph,Spacer,Table,TableStyle,PageBreak,KeepTogether
from reportlab.lib import colors
from reportlab.lib.styles import getSampleStyleSheet,ParagraphStyle
from reportlab.lib.pagesizes import A4
from reportlab.graphics.shapes import Drawing,Rect,String
NAVY=colors.HexColor('#12314b');TEAL=colors.HexColor('#087c78');GRAY=colors.HexColor('#526575')
def render(payload):
 r=payload.get('report',payload)
 if not isinstance(r,dict) or not all(k in r for k in ['flow','sla','rows','from','to','cutoff']):raise ValueError('Invalid report payload')
 if len(r['rows'])>5000:raise ValueError('Report too large')
 styles=getSampleStyleSheet();styles.add(ParagraphStyle(name='BodySLAX',fontName='Helvetica',fontSize=9,leading=13,textColor=NAVY,spaceAfter=6));styles.add(ParagraphStyle(name='CellSLAX',parent=styles['BodySLAX'],fontSize=8,leading=11,spaceAfter=0));styles['Heading1'].textColor=NAVY;styles['Heading1'].fontSize=22;styles['Heading2'].textColor=TEAL;styles['Heading2'].fontSize=13;styles['Heading2'].spaceBefore=16;styles['Heading2'].spaceAfter=8;styles['Heading2'].keepWithNext=True
 def p(v,cell=False):return Paragraph(html.escape(str(v)).replace('\n','<br/>'),styles['CellSLAX' if cell else 'BodySLAX'])
 def table(headers,rows,widths=None):
  data=[[Paragraph(html.escape(str(x)),ParagraphStyle(name='HeaderSLAX',parent=styles['CellSLAX'],textColor=colors.white,fontName='Helvetica-Bold')) for x in headers]]+[[p('N/D' if x is None else x,True) for x in row] for row in rows]
  t=Table(data,colWidths=widths,repeatRows=1,hAlign='LEFT');t.setStyle(TableStyle([('BACKGROUND',(0,0),(-1,0),NAVY),('TEXTCOLOR',(0,0),(-1,0),colors.white),('VALIGN',(0,0),(-1,-1),'TOP'),('LEFTPADDING',(0,0),(-1,-1),7),('RIGHTPADDING',(0,0),(-1,-1),7),('TOPPADDING',(0,0),(-1,-1),6),('BOTTOMPADDING',(0,0),(-1,-1),6),('ROWBACKGROUNDS',(0,1),(-1,-1),[colors.white,colors.HexColor('#f0f5f7')]),('LINEBELOW',(0,0),(-1,0),1,TEAL),('LINEBELOW',(0,1),(-1,-1),.3,colors.HexColor('#d7e1e5'))]));return t
 # Header cells use their own white paragraph style (table TEXTCOLOR does not recolor Paragraph).
 oldtable=table
 def table(headers,rows,widths=None):
  t=oldtable(headers,rows,widths)
  for cell in t._cellvalues[0]:cell.style=ParagraphStyle(name='WhiteCell',parent=styles['CellSLAX'],textColor=colors.white,fontName='Helvetica-Bold')
  return t
 out=io.BytesIO();doc=SimpleDocTemplate(out,pagesize=A4,rightMargin=40,leftMargin=40,topMargin=48,bottomMargin=48,title='SLAX - Relatório de homologação',author='SLAX Service Desk',pageCompression=0)
 W=A4[0]-80;story=[]
 def heading(s):story.append(Paragraph(html.escape(s),styles['Heading2']))
 story+=[p('SLAX  /  SERVICE DESK'),Paragraph('Relatório gerencial<br/>de atendimento',styles['Heading1']),Spacer(1,12),p(r.get('label','HOMOLOGAÇÃO - DADOS SINTÉTICOS')),p(f"Período: {r['from']} a {r['to']}  |  Corte: {r['cutoff']}  |  {r.get('zone','America/Sao_Paulo')}"),p('TESTE DE HOMOLOGAÇÃO. Metas sintéticas sem valor contratual. Não representa operação ou clientes reais.'),p('Escopo: '+r.get('scope','Equipe autorizada')),p('Filtros: '+json.dumps(r.get('filters',{}),ensure_ascii=False)),Spacer(1,10)]
 f=r['flow'];labels={'initial':'Backlog inicial','opened':'Abertos','resolved':'Resoluções','closed':'Fechamentos','reopened':'Reaberturas','final':'Backlog final','overdue':'Vencidos','paused':'Pausados','soon':'Vencendo em 2h','unknown':'Histórico parcial','net':'Saldo da fila','escalated':'Escalados','recurrence':'Recorrências'}
 heading('Sumário executivo');story.append(table(['Indicador','Valor','Indicador','Valor'],[[labels[a],f.get(a),labels[b],f.get(b)] for a,b in [('initial','final'),('opened','resolved'),('closed','reopened'),('overdue','paused'),('soon','unknown')]], [W*.34,W*.16,W*.34,W*.16]));story.append(p('Horas registradas: '+str(round(f.get('minutes',0)/60,2))))
 heading('SLA de resposta e resolução');rows=[]
 for key,label in [('response','Primeira resposta humana'),('resolution','Primeira resolução')]:
  s=r['sla'][key];rows.append([label,f"{s['met']} / {s['total']}",'N/D' if s.get('percent') is None else str(s['percent'])+'%',s.get('overdue'),s.get('soon')])
 story.append(table(['Marco','No prazo / medidos','Cumprimento','Vencidos','Até 2h'],rows,[W*.30,W*.23,W*.19,W*.14,W*.14]))
 d=Drawing(W,85)
 for i,(key,label) in enumerate([('response','Resposta'),('resolution','Resolução')]):
  val=r['sla'][key].get('percent');y=48-i*32;d.add(String(0,y+4,label,fontName='Helvetica',fontSize=9,fillColor=NAVY));d.add(Rect(75,y,W-130,16,fillColor=colors.HexColor('#e4ecef'),strokeColor=None));d.add(Rect(75,y,(W-130)*(val or 0)/100,16,fillColor=TEAL,strokeColor=None));d.add(String(W-45,y+4,'N/D' if val is None else str(val)+'%',fontSize=9,fillColor=NAVY))
 story+=[Spacer(1,8),d]
 for key in ['sla','risk','flow','coverage']:
  if key in r.get('definitions',{}):story.append(p(r['definitions'][key]))
 if r.get('recommendations'):
  heading('Recomendações baseadas nos dados')
  for v in r['recommendations']:story.append(p('• '+v))
 heading('Tempos até o primeiro marco - horas');rows=[]
 for kind,modes in r.get('stats',{}).items():
  for clock,values in modes.items():rows.append([('TMR' if kind=='response' else 'MTTR')+' '+('úteis' if clock=='business' else 'corridas')]+[values.get(k) for k in ['n','mean','median','p90','p95']])
 story.append(table(['Relógio','Amostra','Média','Mediana','P90','P95'],rows,[W*.30]+[W*.14]*5));story.append(p('N/D indica ausência de informação ou amostra insuficiente. P90 exige 10 amostras e P95 exige 20; estes indicadores não medem uptime.'))
 for unit,label in [('month','Mensal'),('week','Semanal'),('day','Diária')]:
  heading('Tendência '+label.lower());items=list(r.get('trends',{}).get(unit,{}).items());story.append(table(['Período','Abertos','Resolvidos','Fechados','Reabertos'],[[date]+[v.get(k,0) for k in ['opened','resolved','closed','reopened']] for date,v in items],[W*.28]+[W*.18]*4))
  if unit=='day' and items:
   selected=items[-31:];chart=Drawing(W,125);peak=max(1,max(max(v.get('opened',0),v.get('resolved',0)) for _,v in selected));bw=(W-15)/len(selected)
   for i,(date,vals) in enumerate(selected):
    for offset,key,col in [(0,'opened',TEAL),(.45,'resolved',NAVY)]:chart.add(Rect(i*bw+offset*bw,20,bw*.38,85*vals.get(key,0)/peak,fillColor=col,strokeColor=None))
    if i%4==0:chart.add(String(i*bw,8,date[-5:],fontSize=7,fillColor=GRAY))
   story+=[Spacer(1,8),chart,p('Gráfico diário: verde = aberturas; azul = resoluções. Mesmos valores da tabela.')]
 groups=[('Idade da fila',(r.get('aging') or {})),('Permanência em status - horas corridas',{k:round(v/3600,2) for k,v in (r.get('durations') or {}).items()}),('Horas por cliente/categoria',{k:round(v/60,2) for k,v in (r.get('hours') or {}).items()})]+list((r.get('groups') or {}).items())
 for label,values in groups:
  if not isinstance(values,dict):continue
  heading(str(label));story.append(table(['Dimensão','Quantidade / horas'],[[k,v] for k,v in values.items()] or [['Sem amostra','N/D']],[W*.72,W*.28]))
 story.append(PageBreak());heading('Registro de atividades e chamados')
 rows=[]
 for x in r['rows']:rows.append([x.get('ticket'),x.get('subject','')+'\n'+x.get('client','')+' / '+x.get('category',''),x.get('status'),x.get('risk') or 'Sem alerta',x.get('minutes')])
 story.append(table(['Chamado','Atividade / cliente','Estado','Risco','Min.'],rows,[W*.18,W*.40,W*.17,W*.17,W*.08]))
 heading('Definições e rastreabilidade')
 for key,value in r.get('definitions',{}).items():story.append(p(str(key)+': '+str(value)))
 story.append(p('Fonte: payload real do Service Desk, mesmas consultas e cálculos usados no dashboard. Base exclusivamente sintética. Relatório de homologação para revisão; distribuição externa automática desativada.'))
 def footer(canvas,doc):
  canvas.saveState();canvas.setStrokeColor(TEAL);canvas.line(40,35,A4[0]-40,35);canvas.setFont('Helvetica',8);canvas.setFillColor(GRAY);canvas.drawString(40,23,'SLAX  |  HOMOLOGAÇÃO SINTÉTICA  |  '+str(r['cutoff']));canvas.drawRightString(A4[0]-40,23,'Página '+str(doc.page));canvas.restoreState()
 doc.build(story,onFirstPage=footer,onLaterPages=footer);return out.getvalue()
if __name__=='__main__':
 if '--serve' in sys.argv:
  from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
  class Handler(BaseHTTPRequestHandler):
   def log_message(self,*args):pass
   def do_POST(self):
    try:
     size=int(self.headers.get('Content-Length','0'))
     if self.path!='/render' or not 0<size<=4000000:raise ValueError()
     content=render(json.loads(self.rfile.read(size)));self.send_response(200);self.send_header('Content-Type','application/pdf');self.send_header('Content-Length',str(len(content)));self.send_header('Cache-Control','no-store');self.end_headers();self.wfile.write(content)
    except Exception:self.send_error(422,'Invalid report')
  ThreadingHTTPServer(('0.0.0.0',8090),Handler).serve_forever()
 else:sys.stdout.buffer.write(render(json.load(sys.stdin)))
