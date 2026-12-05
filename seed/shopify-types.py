# Own Beauty BD — for products added by seed/shopify-convert.py (cl…): sets t (product type, from the Shopify product type)
# and k (skin concern, from the name and description), like the rest of the shop.
#   python3 seed/shopify-types.py <all.json: the Shopify product list>
import json,sys,re,glob,html,os
P=json.load(open(sys.argv[1]))
byv={str(v['id']):p for p in P for v in p['variants']}
FIX={'facewash':'Cleanser','special treatments':'Treatment','special treatment':'Treatment','feedeer':'Feeder','nipple':'Bottle Nipple','lipsticks':'Lipstick',
 'lip pallette':'Lip Palette','eye liner':'Eyeliner','grooming kits':'Combo','baby health & grooming kits':'Grooming Kit','shampoo, special treatments':'Shampoo',
 'bb & cc cream':'BB & CC Cream','bb cream':'BB Cream','eye masks':'Eye Mask','sun stick':'Sun Stick','sun cushion':'Sun Cushion','face razor':'Facial Razor',
 'baby wash & shampoo':'Baby Wash & Shampoo','pacifier & teether':'Pacifier & Teether','hair & body oil':'Hair & Body Oil','cotton swabs':'Cotton Swabs','diapers':'Diapers','wipes':'Wipes'}
CONC=[('Acne',r'acne|pimple|breakout|blemish|blackhead|whitehead|\bbha\b|salicylic|spot patch|tea ?tree'),('Hair fall',r'hair ?fall|hair loss|anti[- ]hair loss|thinning|folligen'),
 ('Dark spots',r'dark spot|pigment|brighten|whiten|melasma|vitamin c|vita[- ]?c\b|niacinamide|tranexamic|\btxa\b|glutathione|dull|tone[- ]?up|arbutin|kojic'),
 ('Sensitive',r'sensitive|soothing|calming|\bcica\b|centella|redness|relief|panthenol|heartleaf'),('Oily skin',r'oily|sebum|\bpores?\b|poremizing|mattif'),
 ('Dry skin',r'\bdry\b|dehydrat|hydrat|moistur|ceramide|hyaluron|barrier')]
SKIN={'Skincare','Sunscreen'}
n=0
for f in glob.glob('data/products/cl*.json'):
    d=json.load(open(f,encoding='utf-8'));p=byv.get(os.path.basename(f)[2:-5])
    if not p:continue
    t=re.sub(r'\s+',' ',(p.get('product_type') or '').strip())
    t=FIX.get(t.lower(),t)
    if d['c']=='Combo':t='Combo'
    if t and d.get('t')!=t:d['t']=t
    k=''
    if d['c'] in SKIN or d['c']=='Hair care':
        txt=(d['n']+' '+re.sub(r'<[^>]+>',' ',html.unescape(p.get('body_html') or ''))[:400]).lower()
        for c,pat in CONC:
            if (c=='Hair fall')!=(d['c']=='Hair care'):continue
            if re.search(pat,txt):k=c;break
    if k:d['k']=k
    else:d.pop('k',None)
    json.dump(d,open(f,'w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'));n+=1
print('updated',n)
