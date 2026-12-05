# Own Beauty BD — adds products from our sister shop on Shopify (choicelegacy.com.bd) that this shop does not have yet.
#   python3 seed/shopify-convert.py <all.json: list of Shopify products from /products.json> <match.json: {shopify id: our id or null}>
# Writes data/products/cl<variant id>.json and data/pdesc/cl<product id>.json for every product whose match is null,
# and images.json (photo address -> m:<id>) for building the photo pack. Run seed/seo-products.py and seed/own-details.py after.
import json,sys,re,os,html,hashlib,collections,glob
from html.parser import HTMLParser
SRC,MATCH=sys.argv[1],sys.argv[2]
OUT='data';IMGS=sys.argv[3] if len(sys.argv)>3 else 'images.json'
P=json.load(open(SRC));M=json.load(open(MATCH))
def clean_nl(s):
    s=(s or '').replace('\r','')
    s=re.sub(r'Choice\s*Legacy(\s*BD)?','Own Beauty BD',s,flags=re.I)
    return re.sub(r'(https?://)?(www\.)?choicelegacy\.com\.bd','ownbeauty.com.bd',s,flags=re.I)
ALLOW={'p','ul','ol','li','strong','b','em','i','br','h3','h4','h5','table','thead','tbody','tr','td','th','blockquote'}
MAP={'h1':'h3','h2':'h3','h3':'h4','h4':'h5','h5':'h5','h6':'h5'}
class San(HTMLParser):
    def __init__(s):super().__init__(convert_charrefs=True);s.o=[];s.skip=0
    def handle_starttag(s,t,a):
        if t in('script','style','iframe','svg','noscript','img','video'):s.skip+=t not in('img',);return
        t=MAP.get(t,t)
        if t in ALLOW and not s.skip:s.o.append('<br>' if t=='br' else '<%s>'%t)
    def handle_endtag(s,t):
        if t in('script','style','iframe','svg','noscript','video'):s.skip=max(0,s.skip-1);return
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
def cut(t,n):
    t=re.sub(r'\s+',' ',t).strip()
    return t if len(t)<=n else t[:n-1].rsplit(' ',1)[0]+'…'
# brand spelling already used in this shop
ours=collections.defaultdict(collections.Counter)
for f in glob.glob(OUT+'/products/*.json'):
    b=json.load(open(f)).get('b','')
    if b:ours[re.sub(r'[^a-z0-9]','',b.lower())][b]+=1
def brand(v):
    v=re.sub(r'^\[|\]$','',html.unescape(v or '').strip()).replace('’',"'")
    if re.fullmatch(r'choice\s*legacy',v,re.I):return 'Own Beauty'
    k=re.sub(r'[^a-z0-9]','',v.lower())
    return ours[k].most_common(1)[0][0] if ours.get(k) else v
CAT=[('Combo',r'^(combo|grooming kits)$'),
 ('Baby care',r'baby|nipple|fee+der|pacifier|teether|sippy|bibs|diaper|feeding|bottle wash|soother|napkin|^wipes$|detergent|cotton swabs'),
 ('Sunscreen',r'^(sunscreen|sun stick|sun cushion)$'),
 ('Kits & tools',r'skincare kit|makeup tools|cotton pad|hair styling tools|hair brush|foot file|bath brushes|eye lash'),
 ('Hair care',r'shampoo|conditioner|hair'),
 ('Makeup',r'setting spray|^powder$|concealer|lipstick|mascara|lip tint|primer|blush|foundation|eye ?liner|bb |eyeshadow|brow|kajal|corrector|lip pallette|highlighter|lip oil'),
 ('Body care',r'body|deodorant|hand cream|bar soap|foot|intimate|talcum|razor|tooth|^mist$'),
 ('Skincare',r'.')]
def category(p):
    t=(p.get('product_type') or '').lower().strip()
    if not t:t='combo' if p['vendor']=='Choice Legacy' else p['title'].lower()
    if p['vendor']=='Choice Legacy' and 'kit' in t:return 'Combo'
    for c,r in CAT:
        if re.search(r,t):break
    if c not in('Combo',) and re.search(r"\b(baby|babies|kids?|newborn)\b|kid[’']s",p['title'],re.I):return 'Baby care'
    return c
PROMISE='<h3>Why buy from Own Beauty BD</h3><ul><li>100% original, from the brand or authorised importers</li><li>Cash on delivery all over Bangladesh</li><li>Return within 3 days if it arrives damaged, leaking or wrong</li><li>Help on WhatsApp before and after you buy</li></ul>'
def img_id(u):
    u=u.split('?')[0]
    return 'm:'+hashlib.sha1(u.encode()).hexdigest()[:16]
images={}
def im(u):
    if not u:return ''
    k=img_id(u);images[k[2:]]=u.split('?')[0];return k
os.makedirs(OUT+'/products',exist_ok=True);os.makedirs(OUT+'/pdesc',exist_ok=True)
n=0;cats=collections.Counter()
for p in P:
    if M.get(str(p['id'])):continue
    b=brand(p['vendor']);c=category(p);cats[c]+=1
    title=html.unescape(p['title']).strip()
    title=re.sub(r'^\s*\[([^\]]+)\]\s*',r'\1 ',title)
    title=re.sub(r'^(%s)\s*[-–:]\s*'%re.escape(p['vendor'].strip('[]')),r'\1 ',title,flags=re.I).strip()
    exp=''
    m=re.search(r'\(\s*exp[\s.:\-]*([^)]+)\)',title,re.I)
    if m:exp=m.group(1).strip();title=(title[:m.start()]+title[m.end():]).strip()
    if b=='Own Beauty':title=re.sub(r'(?i)choice\s*legacy','Own Beauty',title)
    body=p.get('body_html') or ''
    key='cl'+str(p['id']);has=bool(text(body))
    if has:json.dump({'h':sanitize(body)+PROMISE,'d':text(body),'own':1},open(f'{OUT}/pdesc/{key}.json','w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'))
    gal=[im(x['src']) for x in sorted(p['images'],key=lambda x:x.get('position',0))]
    vs=p['variants'];opt=(p.get('options') or [{}])[0].get('name','')
    multi=len(vs)>1
    vtype='color' if re.search(r'colou?r|shade',opt,re.I) else 'size'
    for v in vs:
        lab=(v.get('title') or '').strip()
        if lab.lower()=='default title':lab=''
        price=round(float(v['price'] or 0));old=round(float(v.get('compare_at_price') or 0)) or price
        if price<=0:continue
        main=im((v.get('featured_image') or {}).get('src')) or (gal[0] if gal else '')
        g=[main]+[x for x in gal if x!=main] if main else gal
        name=title
        if lab and lab.lower() not in title.lower():name=f'{title} ({lab})'
        d={'n':name,'b':b,'c':c,'d':cut(text(body),300) if has else '','sku':v.get('sku') or '','p':price,'o':max(old,price),
           'stock':20 if v.get('available') else 0,'img':main,'imgs':g[:6] if len(g)>1 else [],'dk':key if has else '','src':'cl'}
        if re.search(r'[^\x00-\x7f]',name):d['slug']=p['handle']+('-'+re.sub(r'[^a-z0-9]+','-',lab.lower()).strip('-') if multi and lab.isascii() else '-'+str(v['id']) if multi else '')
        if exp:d['exp']=exp
        if multi:d.update({'group':'clg'+str(p['id']),'vtype':vtype,'vlabel':lab or name})
        json.dump(d,open(f"{OUT}/products/cl{v['id']}.json",'w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'));n+=1
json.dump(images,open(IMGS,'w'),indent=0)
print('product files',n,'images',len(images));print(dict(cats))
