# Own Beauty BD — for products added from the sister shop (data/pdesc/cl…): takes "how to use" and the key ingredients
# out of the long description into the use and ing fields, so the How to use and Ingredients tabs show them.
import json,glob,re,html
def txt(h):return re.sub(r'\s+',' ',html.unescape(re.sub(r'<[^>]+>',' ',h))).strip()
def cut(t,n):return t if len(t)<=n else t[:n].rsplit('. ',1)[0].rstrip('.')+'.'
USE=r'how to use|how to apply|directions|how to wear|step[- ]by[- ]step'
nu=ni=0
for f in glob.glob('data/pdesc/cl*.json'):
    d=json.load(open(f,encoding='utf-8'));h=d.get('h','');ch=False
    parts=re.split(r'(<h[3-5]>.*?</h[3-5]>)',h)
    if not d.get('use'):
        for i,p in enumerate(parts):
            m=re.match(r'<h[3-5]>(.*?)</h[3-5]>',p)
            if m and re.search(USE,txt(m.group(1)),re.I) and i+1<len(parts):
                body=parts[i+1];items=[txt(x) for x in re.findall(r'<li>(.*?)</li>',body,re.S)]
                t=' '.join(x if x.endswith('.') else x+'.' for x in items if x) if items else txt(body)
                if len(t)>20:d['use']=cut(t,600);ch=True;nu+=1;break
        if not d.get('use'):   # a bold "How to use:" line inside a paragraph
            m=re.search(r'<(?:b|strong)>\s*(?:%s)[^<]*</(?:b|strong)>(.*?)</(?:p|li)>'%USE,h,re.I|re.S)
            if m and len(txt(m.group(1)))>20:d['use']=cut(txt(m.group(1)).lstrip(':- '),600);ch=True;nu+=1
    if not d.get('ing'):
        for i,p in enumerate(parts):
            m=re.match(r'<h[3-5]>(.*?)</h[3-5]>',p)
            if m and re.search(r'ingredient|active',txt(m.group(1)),re.I) and i+1<len(parts):
                names=[txt(x).rstrip(':').strip() for x in re.findall(r'<li>\s*(?:<p>)?\s*<(?:b|strong)>(.*?)</(?:b|strong)>',parts[i+1],re.S)]
                names=[re.sub(r'\s*\(.*?\)','',x) for x in names if 2<len(x)<60]
                if names:d['ing']='Key ingredients: '+', '.join(names[:6])+'.';ch=True;ni+=1;break
    if ch:json.dump(d,open(f,'w',encoding='utf-8'),ensure_ascii=False,separators=(',',':'))
print('how to use',nu,'key ingredients',ni)
