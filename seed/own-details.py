# Own Beauty BD — rebuilds the long product details in data/pdesc in our own order and words:
# our own "About this product" text, then the factual parts (benefits, who it suits, how to use,
# ingredients, origin, safety) and our shop promise. Long copied prose (overview, brand story,
# FAQ, "why you'll love it") is left out. Run from the repository root: python3 seed/own-details.py
import json,os,re
D='data/pdesc'
KEEP=[('Benefits',r'^(key )?benefits'),('Who it suits',r'^(suitable for|who can use)'),('How to use',r'^how to use'),('Avoid',r'^how not to use'),
 ('Key ingredients',r'^key ingredients'),('Full ingredient list',r'^(full )?ingredients?( list)?$|^full ingredient|^full material'),('Scent',r'^(fragrance profile|key fragrance notes)'),
 ('Safety',r'^(safety|important note)'),('Made in',r'^(made in|country of origin)')]
PROMISE='<h3>Why buy from Own Beauty BD</h3><ul><li>100% original, from the brand or authorised importers</li><li>Cash on delivery all over Bangladesh</li><li>Return within 3 days if it arrives damaged, leaking or wrong</li><li>Help on WhatsApp before and after you buy</li></ul>'
def norm(t):return re.sub(r'^[a-z]\.\s*|^\d+\.\s*|[“”"]','',re.sub(r'<[^>]+>','',t).replace('&amp;','&').strip().lower())
def sections(h):
    parts=re.split(r'(<h[3-5]>.*?</h[3-5]>)',h);out=[];cur=None
    for p in parts:
        m=re.match(r'<h[3-5]>(.*?)</h[3-5]>',p)
        if m:cur=[norm(m.group(1)),''];out.append(cur)
        elif cur:cur[1]+=p
    return out
def clean_body(b):
    b=re.sub(r'(?i)empress origin|own beauty bd delivers[^.<]*\.?','',b)
    b=re.sub(r'\s{2,}',' ',b).strip()
    return b
n=0
for f in sorted(os.listdir(D)):
    p=f'{D}/{f}';d=json.load(open(p,encoding='utf-8'))
    src=d.get('h','')
    if not src or d.get('own'):continue   # already rebuilt
    got={}
    for k,v in sections(src):
        for title,pat in KEEP:
            if re.search(pat,k) and title not in got:
                body=clean_body(v)
                if title in('Benefits','Who it suits','Avoid') and '<li>' not in body:break   # only short lists, not prose
                if len(re.sub(r'<[^>]+>','',body).strip())<3:break
                got[title]=body;break
    html=''   # our own short text (d) is shown above these details
    for title,_ in KEEP:
        if title in got:html+=f'<h3>{title}</h3>{got[title]}'
    html+=PROMISE
    d['h']=html;d['own']=1
    json.dump(d,open(p,'w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'));n+=1
print('details rebuilt',n)
