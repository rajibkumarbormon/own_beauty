# Own Beauty BD — after seed/seo-products.py: removes an added product (cl…) when this shop already has one with the same address (same name and size).
import json,glob,os
have={json.load(open(f))['slug'] for f in glob.glob('data/products/*.json') if not os.path.basename(f).startswith('cl')}
gone=0;seen=set()
for f in sorted(glob.glob('data/products/cl*.json')):
    s=json.load(open(f))['slug']
    if s in have or s in seen:os.remove(f);gone+=1
    else:seen.add(s)
used={json.load(open(f)).get('dk') for f in glob.glob('data/products/*.json')}
for f in glob.glob('data/pdesc/cl*.json'):
    if os.path.basename(f)[:-5] not in used:os.remove(f)
print('duplicates removed',gone)
