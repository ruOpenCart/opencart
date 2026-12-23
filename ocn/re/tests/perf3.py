"""Local, bounded RE2 HTTP smoke load, standard library only."""
from concurrent.futures import ThreadPoolExecutor
from math import ceil
from statistics import median
from time import perf_counter
from urllib.request import Request, urlopen
import re

BASE = 'http://127.0.0.1:4398/'
ROUTES = ['', 'laptop-notebook', 'fixture-777', 'search?search=Fixture+777']

def request(path):
    start = perf_counter()
    with urlopen(Request(BASE + path, headers={'Host': 'localhost:4398'}), timeout=45) as response:
        body = response.read()
        if (response.status != 200 or response.url != BASE + path or b'id="content"' not in body
                or re.search(rb'Fatal error:|Warning:|Deprecated:|Notice:', body)
                or (path and (b'Fixture ' if path == 'laptop-notebook' else b'Fixture 777') not in body)):
            raise ValueError((path, response.status, len(body)))
    return round((perf_counter() - start)*1000)

if __name__ == '__main__':
    for path in ROUTES:
        print('warm', path, request(path), flush=True)
    for workers in [1, 4]:
        with ThreadPoolExecutor(workers) as pool:
            start = perf_counter()
            count = 4 if workers == 1 else 10
            times = list(pool.map(request, ROUTES * count))
            print(workers, len(times), 'requests, req/s', round(len(times)/(perf_counter()-start),2),
                  'p50', median(times), 'p95', sorted(times)[ceil(len(times)*.95)-1],
                  'route medians', [median(times[i::len(ROUTES)]) for i in range(len(ROUTES))], flush=True)
