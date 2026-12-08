# Hook de zap-api-scan.py (option --hook) : avant l'arrêt de ZAP, écrit zap-coverage.txt,
# la liste des routes réellement appelées avec les statuts HTTP obtenus.
# Sert de preuve que le scan a bien couvert les routes protégées par JWT
# (un 401 signalerait un jeton absent ou refusé).
import collections
import re


def zap_pre_shutdown(zap):
    counts = collections.Counter()
    start, page = 0, 500
    while True:
        messages = zap.core.messages(baseurl='http://localhost:3000', start=start, count=page)
        if not messages:
            break
        for message in messages:
            request_line = message['requestHeader'].split('\r\n', 1)[0].split(' ')
            status_line = message['responseHeader'].split('\r\n', 1)[0].split(' ')
            method = request_line[0]
            path = request_line[1].split('://', 1)[-1]
            path = '/' + path.split('/', 1)[1] if '/' in path else '/'
            path = path.split('?', 1)[0]
            # Regroupe les identifiants numériques pour obtenir une ligne par route.
            route = re.sub(r'/\d+(?=/|$)', '/{id}', path)
            status = status_line[1] if len(status_line) > 1 else '?'
            counts[(route, method, status)] += 1
        start += page

    api = {k: n for k, n in counts.items() if re.match(r'^/(v1|health)(/|$)', k[0])}
    probes = sum(n for k, n in counts.items() if k not in api)
    with open('/zap/wrk/zap-coverage.txt', 'w', encoding='utf-8') as out:
        out.write('# Routes de l\'API appelées par ZAP : route, méthode, statut HTTP, nombre de requêtes.\n')
        out.write('# Statut 0 : requête interne de ZAP sans réponse enregistrée.\n')
        for (route, method, status), n in sorted(api.items()):
            out.write(f'{route}\t{method}\t{status}\t{n}\n')
        out.write(f'# Hors API (sondes de fichiers et chemins connus) : {probes} requêtes.\n')
