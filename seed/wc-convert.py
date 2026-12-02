# Converts the WooCommerce product export into Own Beauty BD data files:
#   data/products/w<ID>.json  (one per simple product / per variation)
#   data/pdesc/<key>.json     (long description, loaded only on the product page)
#   data/catalog.json         (replace: every product not listed is removed)
#   data/categories.json      (categories that must exist)
import csv,sys,re,json,os,html,collections
from html.parser import HTMLParser
csv.field_size_limit(10**9)
SRC,OUT=sys.argv[1],sys.argv[2]
# optional: old shop name and domain to replace with Own Beauty BD in the texts
OLD_NAME=sys.argv[3] if len(sys.argv)>3 else ''
OLD_DOMAIN=sys.argv[4] if len(sys.argv)>4 else ''
rows=list(csv.DictReader(open(SRC,encoding='utf-8-sig')))
def clean_nl(s):
    s=(s or '').replace('\\n','\n').replace('\\r','')
    if OLD_NAME:s=re.sub(re.escape(OLD_NAME)+r'(\s+BD)?','Own Beauty BD',s,flags=re.I)
    if OLD_DOMAIN:s=re.sub(r'(https?://)?(www\.)?'+re.escape(OLD_DOMAIN)+r'(?!/wp-content)','ownbeauty.com.bd',s,flags=re.I)
    return s
ALLOW={'p','ul','ol','li','strong','b','em','i','br','h3','h4','h5','table','thead','tbody','tr','td','th','blockquote'}
MAP={'h1':'h3','h2':'h3','h3':'h4','h4':'h5','h5':'h5','h6':'h5'}
class San(HTMLParser):
    def __init__(s):super().__init__(convert_charrefs=True);s.o=[];s.skip=0
    def handle_starttag(s,t,a):
        if t in('script','style','iframe','svg','noscript'):s.skip+=1;return
        t=MAP.get(t,t)
        if t in ALLOW and not s.skip:s.o.append('<br>' if t=='br' else '<%s>'%t)
    def handle_endtag(s,t):
        if t in('script','style','iframe','svg','noscript'):s.skip=max(0,s.skip-1);return
        t=MAP.get(t,t)
        if t in ALLOW and t!='br' and not s.skip:s.o.append('</%s>'%t)
    def handle_data(s,d):
        if not s.skip:s.o.append(html.escape(d,quote=False))
def sanitize(h):
    p=San();p.feed(clean_nl(h));x=''.join(p.o)
    x=re.sub(r'\s*\n\s*',' ',x);x=re.sub(r'<(p|li|h3|h4|h5|strong|b|em)>\s*</\1>','',x);x=re.sub(r'(<br>\s*){2,}','<br>',x)
    return x.strip()
def text(h):
    h=clean_nl(h);h=re.sub(r'<(br|/p|/li|/h\d|/tr)[^>]*>','\n',h,flags=re.I);h=re.sub(r'<li[^>]*>','• ',h,flags=re.I)
    t=html.unescape(re.sub(r'<[^>]+>','',h));t=re.sub(r'[ \t\xa0]+',' ',t);t=re.sub(r'\n\s*\n+','\n',t)
    return t.strip()
def flat(t):return re.sub(r'\s+',' ',t).strip()
def cut(t,n):
    t=flat(t)
    return t if len(t)<=n else t[:n-1].rsplit(' ',1)[0]+'…'
def sections(h):
    h=clean_nl(h);parts=re.split(r'(<h[1-6][^>]*>.*?</h[1-6]>)',h,flags=re.S|re.I);out=[];cur=None
    for p in parts:
        m=re.match(r'<h[1-6][^>]*>(.*?)</h[1-6]>',p,re.S|re.I)
        if m:cur=[flat(text(m.group(1))).lower(),''];out.append(cur)
        elif cur:cur[1]+=p
    return out
def pick(secs,pat,bad=None):
    for k,v in secs:
        k2=re.sub(r'^[a-z]\.\s*|^\d+\.\s*','',k)
        if re.search(pat,k2) and not (bad and re.search(bad,k2)):return v
    return ''
def cat_of(paths):
    P=[p.strip() for p in paths.split(',') if p.strip()];j=' | '.join(P).lower()
    if re.search(r'\bsun',j):return 'Sunscreen'
    if 'combos' in j:return 'Combo'
    if 'makeup' in j:return 'Makeup'
    if 'hair care' in j:return 'Hair care'
    if 'fragrance' in j:return 'Fragrance'
    if 'baby care' in j:return 'Baby care'
    if 'kits & devices' in j:return 'Kits & tools'
    if 'vitamins' in j:return 'Supplements'
    if 'facial skincare' in j or 'eye care' in j or 'lip care' in j:return 'Skincare'
    if 'body care' in j:return 'Body care'
    if 'moisturizing lotion' in j and 'moisturizing lotion & cream > moisturizing lotion' in j and 'skincare' not in j:return 'Body care'
    return 'Skincare'
TYPEMAP={'Cleanser':'Cleanser','Serum':'Serum','Ampoule':'Serum','Essence':'Serum','Toner':'Toner','Toner Pads':'Toner Pad','Sunscreens':'Sunscreen','Sun Stick':'Sunscreen','Sun Water':'Sunscreen',
 'Cream':'Moisturizer','Night Cream':'Moisturizer','Moisturizers':'Moisturizer','Face Masks & Scrubs':'Face Mask','Eye Creams':'Eye Cream','Cleansing Oil':'Cleansing Oil','Micellar Water':'Micellar Water',
 'Face Mist':'Face Mist','Lip Balms':'Lip Balm','Lip Tint':'Lip Tint','Shampoo & Conditioners':'Shampoo','Hair Mask':'Hair Mask','Hair Oil':'Hair Oil','Lotion':'Body Lotion','Body Wash':'Body Wash',
 'Deodorant':'Deodorant','Foundation':'Foundation','Concealer':'Concealer','Primer':'Primer','Loose Powder':'Powder','Lipstick':'Lipstick','Acne Patches':'Pimple Patch'}
def type_of(paths):
    for p in paths.split(','):
        leaf=p.strip().split('>')[-1].strip()
        if leaf in TYPEMAP:return TYPEMAP[leaf]
    return ''
CONC=[('Acne',r'acne|pimple|breakout|blemish|blackhead|bha\b|salicylic'),('Hair fall',r'hair ?fall|hair loss|thinning'),('Dark spots',r'dark spot|pigment|brighten|whiten|melasma|vitamin c|niacinamide|dull'),
 ('Sensitive',r'sensitive|soothing|calming|cica|centella|redness'),('Oily skin',r'oily|sebum|pore'),('Dry skin',r'\bdry\b|dehydrat|hydrat|moistur|ceramide')]
def concern(*s):
    t=' '.join(s).lower()
    for k,pat in CONC:
        if re.search(pat,t):return k
    return ''
def imgs(s):return [u.strip() for u in (s or '').split(',') if u.strip().startswith('https://')]
def num(v):
    try:return float(v) if '.' in v else int(v)
    except:return 0
pub=[x for x in rows if x['Published']=='1']
bysku={x['SKU']:x for x in pub if x['SKU']}
byid={x['ID']:x for x in pub}
parents_with_vars=collections.defaultdict(list)
for x in pub:
    if x['Type']=='variation' and x['Parent']:parents_with_vars[x['Parent']].append(x)
os.makedirs(OUT+'/products',exist_ok=True);os.makedirs(OUT+'/pdesc',exist_ok=True)
ids=[];cats=collections.Counter();npd=0
def base(x):
    long=x['Description'];secs=sections(long)
    use=text(pick(secs,r'how to use',r'not to use'))
    keys=pick(secs,r'key ingredient');full=text(pick(secs,r'full ingredient|^ingredients'))
    names=[flat(re.split(r'\s[–—-]\s|:',text(li))[0]).strip('• ') for li in re.findall(r'<li[^>]*>(.*?)</li>',clean_nl(keys),re.S)]
    names=[n for n in names if 1<len(n)<40][:6]
    ing=(('Key ingredients: '+', '.join(names)+'. ') if names else '')+full
    sd=text(x['Short description']) or text(re.split(r'<h[1-6]',clean_nl(long),maxsplit=1)[0]) or text(long)
    name=html.unescape(x['Name']).strip()
    return {'b':(html.unescape(x['Brands'].split(',')[0].strip()) or name.split(' ')[0]),'c':cat_of(x['Categories']),'t':type_of(x['Categories']),
     'k':concern(name,x['Tags'],sd[:400]),'d':cut(sd,150),'ing':(('Key ingredients: '+', '.join(names)+'.') if names else ''),'sku':x['SKU'],
     '_full':{'d':cut(sd,600),'use':cut(use,900),'ing':cut(ing,1500)}}
def price(x,par=None):
    sp,rp=num(x['Sale price']),num(x['Regular price'])
    if not rp and par:rp=num(par['Regular price'])
    p=sp or rp;return p,(rp if rp>p else p)
def stock(x):
    s=x['Stock'].strip()
    if s not in('',):return max(0,int(float(s)))
    return 30 if x['In stock?']=='1' else 0
def write(pid,doc):
    doc.pop('_full',None);doc={k:v for k,v in doc.items() if v not in('',None,[])}
    doc['forceStock']=True
    json.dump(doc,open(f'{OUT}/products/{pid}.json','w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'))
    ids.append(pid);cats[doc['c']]+=1
def pdesc(key,x,b):
    global npd
    h=sanitize(x['Description'])
    if len(h)>40 or b['_full']['use']:json.dump({'h':h,**b['_full']},open(f'{OUT}/pdesc/{key}.json','w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'));npd+=1;return True
    return False
skipped=0
for x in pub:
    if x['Type']=='simple':
        b=base(x);p,o=price(x);g=imgs(x['Images'])[:6]
        if not p:skipped+=1;continue
        pid='w'+x['ID'];has=pdesc(pid,x,b)
        write(pid,{'n':html.unescape(x['Name']).strip(),**b,'p':p,'o':o,'stock':stock(x),'img':g[0] if g else '','imgs':g if len(g)>1 else [],'dk':pid if has else ''})
    elif x['Type']=='variable':
        vs=parents_with_vars.get(x['SKU'])or parents_with_vars.get('id:'+x['ID'])or[]
        b=base(x);pg=imgs(x['Images'])[:6];key='w'+x['ID'];has=pdesc(key,x,b)
        attr=(x['Attribute 1 name'] or 'Size').lower();vtype='color' if 'colo' in attr else 'size'
        group='wg'+x['ID']
        if not vs:skipped+=1;continue
        for v in sorted(vs,key=lambda v:int(v['Position'] or 0)):
            p,o=price(v,x)
            if not p:skipped+=1;continue
            lab=(v['Attribute 1 value(s)'] or re.sub(r'^.* - ','',v['Name'])).strip()
            vi=imgs(v['Images'])[:1];main=(vi or pg or [''])[0];g=[main]+[u for u in pg if u!=main] if main else pg
            st=stock(v) if (v['Stock'].strip() or v['In stock?']) else stock(x)
            write('w'+v['ID'],{'n':f"{html.unescape(x['Name']).strip()} ({lab})",**b,'p':p,'o':o,'stock':st,'img':main,'imgs':g[:6] if len(g)>1 else [],
              'group':group,'vtype':vtype,'vlabel':lab,'dk':key if has else ''})
json.dump({'replace':True,'ids':ids},open(OUT+'/catalog.json','w'),separators=(',',':'))
NEW=['Fragrance','Baby care','Kits & tools','Supplements']
json.dump([{'id':c} for c in ['Skincare','Sunscreen','Makeup','Hair care','Body care','Combo']+NEW],open(OUT+'/categories.json','w'),indent=0)
# photos: product files point at photo packs (m:<sha1 of the address>), never at the old website
import hashlib
def tk(u):return 'm:'+hashlib.sha1(u.encode()).hexdigest()[:16] if u.startswith('https://') else u
for f in os.listdir(OUT+'/products'):
    p=OUT+'/products/'+f;d=json.load(open(p,encoding='utf-8'))
    if d.get('img'):d['img']=tk(d['img'])
    if d.get('imgs'):d['imgs']=[tk(u) for u in d['imgs']]
    json.dump(d,open(p,'w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'))
print('products',len(ids),'pdesc',npd,'skipped',skipped);print(cats)
allimg=set()
for f in os.listdir(OUT+'/products'):
    d=json.load(open(OUT+'/products/'+f));allimg.update([d.get('img','')]+d.get('imgs',[]))
allimg.discard('');print('unique images',len(allimg))
