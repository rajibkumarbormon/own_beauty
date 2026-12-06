# Own Beauty BD — tidies product names and writes SEO fields for every product in data/products:
#   n (brand + clean name), slug, seoTitle, seoDesc, d (our own short text), exp (expiry, shown as a badge)
# and our own short description in data/pdesc. Run from the repository root: python3 seed/seo-products.py
import json,os,re,hashlib,collections
import sys; sys.exit('seo-products.py is replaced: titles by seed/seo-titles.py, texts by seed/own-words.py (running this would undo them).')
P='data/products';D='data/pdesc'
prods={f[:-5]:json.load(open(f'{P}/{f}',encoding='utf-8')) for f in os.listdir(P) if f.endswith('.json')}
descs={f[:-5]:json.load(open(f'{D}/{f}',encoding='utf-8')) for f in os.listdir(D) if f.endswith('.json')}
def slug(s):return re.sub(r'[^a-z0-9]+','-',s.lower()).strip('-')
# one spelling per brand (the most used; mixed case wins a tie)
cnt=collections.defaultdict(collections.Counter)
for p in prods.values():
    b=re.sub(r'\s+',' ',str(p.get('b',''))).strip()
    if b:cnt[b.lower()][b]+=1
# the spelling most product names start with (e.g. Aveeno, not AVEENO; COSRX stays COSRX)
starts=collections.defaultdict(collections.Counter)
for p in prods.values():
    b=re.sub(r'\s+',' ',str(p.get('b',''))).strip()
    if b and p['n'].lower().startswith(b.lower()):starts[b.lower()][p['n'][:len(b)]]+=1
BR={k:(starts[k].most_common(1)[0][0] if starts[k] else sorted(v.items(),key=lambda x:(-x[1],x[0].isupper()))[0][0]) for k,v in cnt.items()}
UNIT={'ml':'ml','g':'g','gm':'g','gms':'g','gram':'g','grams':'g','oz':'oz','pcs':'pcs','pc':'pc','pads':' pads','pad':' pad','sheets':' sheets','sheet':' sheet','patches':' patches','ea':'ea','l':'L','kg':'kg','capsules':' capsules','caps':' caps','tablets':' tablets'}
SIZE=r'(\d+(?:\.\d+)?)\s*(ml|gms?|grams?|g|oz|pcs|pc|pads?|sheets?|patches|ea|l|kg|capsules|caps|tablets)\b'
def clean(n,b):
    exp=''
    m=re.search(r'[(*]\s*Expiry\s*Date(?:\s*of\s*[^=)]*=)?\s*:?\s*([0-9/.\- ]+?)\s*[)*]',n,re.I)
    if m:exp=m.group(1).strip();n=n.replace(m.group(0),' ')
    n=re.sub(r'\(\s*\)','',re.sub(r'\s+\)',')',n))
    n=re.sub(r'\s{2,}',' ',n).strip(' -–,')
    B=BR.get(b.lower(),b)
    return n,exp,B
import unicodedata
def plain(t):return ''.join(c for c in unicodedata.normalize('NFD',t) if unicodedata.category(c)!='Mn').lower()
def strip_brand(n,bs):
    """The product name without the brand in front (the brand is shown on its own above the name)."""
    for b in sorted({x for x in bs if x},key=len,reverse=True):
        if plain(n).startswith(plain(b)+' ') or plain(n).startswith(plain(b)+'-'):
            r=n[len(b):].lstrip(' -–:,')
            if b.lower().startswith("l'or") and r.startswith('Paris '):r=r[6:]
            return r if len(r)>3 else n
    return n
def has_brand(n,B):
    """True when the name already starts with the brand in another spelling (PURITO / Purito Seoul, Dr.Althea / Dr. Althea, Mary&May / MARY & MAY)."""
    an=re.sub(r'[^a-z0-9]','',plain(n));ab=re.sub(r'[^a-z0-9]','',plain(B))
    if not ab:return True
    w1=re.sub(r'[^a-z0-9]','',plain(B.split()[0])) if B.split() else ''
    n1=re.sub(r'[^a-z0-9]','',plain(n.split()[0])) if n.split() else ''
    return an.startswith(ab) or (len(w1)>=4 and an.startswith(w1)) or (len(n1)>=4 and n1 in ab)
def size_of(n):
    m=re.search(SIZE,n,re.I);return (m.group(1)+UNIT[m.group(2).lower()]) if m else ''
MAXT=60
NOUNS=r'\b(cleanser|cleansing|oil|serum|cream|creme|toner|shampoo|conditioner|mask|lotion|wash|sunscreen|sun|gel|essence|ampoule|foam|balm|mist|highlighter|lipstick|tint|pads?|patch(?:es)?|deodorant|spray|powder|foundation|cushion|primer|scrub|stick|soap|perfume|cologne|treatment|emulsion|water|milk|peel|exfoliator|blush|concealer|mascara|liner|palette|brush|set|kit|capsules?|tablets?|gummies|butter|jelly|pack|sheet|spf|fluid|tonic|soother|moisturi[sz]er)\b'
def seo_name(n):
    """Tidy version of a name for Google titles only (the shop shows the name as written)."""
    n=re.sub(r'\s+[:|]\s+',' ',n)
    n=re.sub(r'\s+[–-]\s+(?=\(?\d)',' ',n)
    n=re.sub(r'\(\s*'+SIZE+r'\s*\)',lambda m:m.group(1)+UNIT[m.group(2).lower()],n,flags=re.I)
    n=re.sub(r'\(\s*mini\s*\)','Mini',n,flags=re.I)
    return re.sub(r'\s{2,}',' ',n).strip(' -–,')
def title(n,B):
    n=seo_name(n)
    core=re.sub(r'\s*\([^)]*\)','',n).strip()
    for c in (f'{n} Price in Bangladesh',f'{core} Price in Bangladesh',f'{n} Price in BD',f'{core} Price in BD'):
        if len(c)<=MAXT:return c
    sz=size_of(core);words=(re.sub(re.escape(sz),'',core) if sz else core).replace(' + ',' ').split()
    # keep the product word (Cleanser, Oil, Serum, Shampoo…) and drop the variant words after it
    hi=-1
    for i,w in enumerate(words):
        if i>=1 and re.search(NOUNS,w,re.I):hi=i
    if hi>0:
        headw=re.match(r'.*?\b('+NOUNS[3:-3]+r')\b',words[hi],re.I);head=headw.group(1) if headw else words[hi]
        body=words[:hi]
    else:head='';body=words
    end=(' '+head if head else '')+(' '+sz if sz else '')+' Price in BD'
    out=[]
    for w in body:
        if len(' '.join(out+[w])+end)>MAXT:break
        out.append(w)
    while out and out[-1].lower() in ('&','and','with','for','+','-','–','of'):out.pop()
    return re.sub(r'\s{2,}',' ',' '.join(out)+end).strip()
TYPE={'Cleanser':'gentle face cleanser','Cleansing Oil':'cleansing oil that melts makeup and sunscreen','Micellar Water':'micellar water for quick, gentle cleansing','Toner':'hydrating toner','Toner Pad':'pre-soaked toner pad',
 'Serum':'concentrated serum','Moisturizer':'moisturiser','Sunscreen':'daily sunscreen','Face Mask':'face mask','Sheet Mask':'sheet mask','Eye Cream':'eye cream','Face Mist':'face mist','Lip Balm':'lip balm','Lip Tint':'lip tint',
 'Shampoo':'shampoo','Conditioner':'conditioner','Hair Mask':'hair mask','Hair Oil':'hair oil','Body Lotion':'body lotion','Body Wash':'body wash','Deodorant':'deodorant','Foundation':'foundation','Concealer':'concealer','Primer':'primer','Powder':'face powder','Lipstick':'lipstick','Pimple Patch':'pimple patch'}
CAT={'Skincare':'skincare product','Sunscreen':'sunscreen','Makeup':'makeup product','Hair care':'hair care product','Body care':'body care product','Fragrance':'fragrance','Baby care':'baby care product','Kits & tools':'beauty tool','Supplements':'beauty supplement','Combo':'skincare set'}
CON={'Acne':'acne-prone skin and breakouts','Dark spots':'dark spots and dull skin','Dry skin':'dry, dehydrated skin','Oily skin':'oily skin and large pores','Sensitive':'sensitive, easily irritated skin','Hair fall':'hair fall and weak hair'}
SKIN={'Skincare','Sunscreen','Makeup','Combo'}
def concern_of(p):
    k=p.get('k','')
    if p.get('c') in SKIN:return k
    if p.get('c')=='Hair care' and k=='Hair fall':return k
    return ''
def kind(p):return TYPE.get(p.get('t',''),CAT.get(p.get('c',''),'beauty product'))
def ings(p,full):
    m=re.search(r'Key ingredients:\s*(.+?)(?:\.\s|\.$|$)',(p.get('ing') or '')+' '+(full.get('ing') or ''))
    if not m:return []
    out=[re.sub(r'\s*\([^)]*\)?','',x).strip(' .') for x in m.group(1).split(',')]
    return [x for x in out if 1<len(x)<40][:3]
def origin(full):
    h=full.get('h','');m=re.search(r'<h\d>(?:[A-Z]\.\s*)?(?:Made In|Country of Origin)[^<]*</h\d>\s*(?:<[^>]+>\s*)*([A-Za-z ]{2,20})',h,re.I)
    o=(m.group(1).strip() if m else '')
    return o if o and len(o.split())<=3 and not o.lower().startswith(('the','this','it')) else ''
def pick(key,opts):return opts[int(hashlib.md5(key.encode()).hexdigest(),16)%len(opts)]
def andl(x):return x[0] if len(x)==1 else ', '.join(x[:-1])+' and '+x[-1]
def short_text(pid,p,n,B,full):
    k=kind(p);I=ings(p,full);c=CON.get(concern_of(p));sz=size_of(n);o=origin(full)
    art='an' if k[0] in 'aeiou' else 'a'
    s1=pick(pid+'a',[f'{n} is {art} {k} from {B}.',f'From {B}, the {re.sub(r"^"+re.escape(B)+r"\s*","",n)} is {art} {k}.',f'{B} made this {k} for everyday care.'])
    s2=''
    if I and c:s2=pick(pid+'b',[f'With {andl(I)}, it is a good pick for {c}.',f'It is made with {andl(I)} and suits {c}.'])
    elif I:s2=pick(pid+'b',[f'Key ingredients: {andl(I)}.',f'It is made with {andl(I)}.'])
    elif c:s2=pick(pid+'b',[f'It is a good pick for {c}.',f'Choose it for {c}.'])
    s3=(f'Made in {o}. ' if o else '')+pick(pid+'c',[f'100% original{" "+sz+" pack" if sz else ""}, delivered across Bangladesh with cash on delivery by Own Beauty BD.',f'Get the original{" "+sz if sz else ""} from Own Beauty BD with cash on delivery all over Bangladesh.'])
    return ' '.join(x for x in (s1,s2,s3) if x)
def meta(pid,p,n,full):
    pr=int(p.get('p',0));o=int(p.get('o',0) or 0);off=round((o-pr)/o*100) if o>pr>0 else 0
    I=ings(p,full);c=CON.get(concern_of(p))
    a=f'Buy original {n} in Bangladesh at ৳{pr:,}'+(f' ({off}% off)' if off>=3 else '')+'.'
    parts=[f'{kind(p).capitalize()} for {c}.' if c else f'100% authentic {kind(p)}.',f'With {andl(I[:2])}.' if I else '','Cash on delivery.']
    for drop in ([],[1],[0,1]):
        s=' '.join([a]+[x for i,x in enumerate(parts) if x and i not in drop])
        if len(s)<=158:return s
    return a[:155].rsplit(' ',1)[0]+'…'
def cut(t,n):return t if len(t)<=n else t[:n-1].rsplit(' ',1)[0]+'…'
changed=0
for pid,p in prods.items():
    full=descs.get(p.get('dk',''),{})
    n0,exp,B=clean(p['n'],p.get('b',''))
    short=strip_brand(n0,[p.get('b',''),B])
    n=short if has_brand(short,B) else n0 if (short!=n0 or plain(B) in plain(n0)) else f'{B} {short}'   # full name with the brand once, for Google   # full name with brand, for Google
    p['n']=n;p['b']=B                 # shop title = brand + product name (brand once), like most BD beauty shops
    if p.get('k') and not concern_of(p):p.pop('k')   # a skin concern only on skin products (hair fall on hair care)
    if exp:p['exp']=exp
    p['slug']=p.get('slug') or slug(n)   # the address never changes once set
    p['seoTitle']=title(n,B)
    p['seoDesc']=meta(pid,p,seo_name(n),full)
    txt=short_text(pid,p,seo_name(n),B,full)
    p['d']=cut(txt,150)
    p.pop('forceStock',None)          # keep the stock the shop has now
    if p.get('dk') and p['dk'] in descs and not descs[p['dk']].get('_ours'):
        if p.get('group'):txt=short_text(p['dk'],p,re.sub(r'\s*\([^)]*\)\s*$','',re.sub(r'\s*\d+(\.\d+)?(ml|g|oz|pcs|pc)\b\s*$','',n)),B,full)
        descs[p['dk']]['d']=txt;descs[p['dk']]['_ours']=1
    json.dump(p,open(f'{P}/{pid}.json','w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'));changed+=1
for k,d in descs.items():
    d.pop('_ours',None);json.dump(d,open(f'{D}/{k}.json','w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'))
print('products',changed,'brands',len(BR))
