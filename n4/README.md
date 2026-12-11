# TP S14 — Service SOAP d'arrosage

Le service retenu en S13 est **Arrosage**. Le contrat WSDL 1.1 est écrit dans
[`service.wsdl`](service.wsdl) : style document/literal, namespace
`urn:serre-connectee:arrosage` et opération `DemanderArrosage`.

## Consommer le service public

Lecture du WSDL de bas en haut :

| Partie | Élément public |
|---|---|
| service / port | `NumberConversion` / `NumberConversionSoap`, adresse `https://www.dataaccess.com/webservicesserver/NumberConversion.wso` |
| binding | `NumberConversionSoapBinding`, SOAP 1.1, style `document`, transport HTTP, `soapAction` vide |
| portType | `NumberConversionSoapType`, opérations `NumberToWords` et `NumberToDollars` |
| messages | Un message d'entrée et un message de sortie par opération, chaque part référence un élément global |
| types | `NumberToWords.ubiNum` : `xs:unsignedLong`; `NumberToDollars.dNum` : `xs:decimal`; les deux résultats : `xs:string` |

Les requêtes nominale et invalide sont dans `exemples/public-requete.xml` et
`exemples/public-requete-invalide.xml`. Pour enregistrer les réponses :

```sh
sh n4/exemples/commande-public.sh > n4/exemples/public-reponse.xml
sh n4/exemples/commande-public-invalide.sh > n4/exemples/public-reponse-invalide.xml
```

Le WSDL public a été récupéré en GET. Les POST ont échoué depuis l'environnement
de travail avec `curl: (56) Recv failure: Connection reset by peer` et HTTP 000.
La trace est dans `exemples/public-echec-reseau.txt` ; aucune réponse SOAP n'a
été inventée. Depuis un réseau autorisé, lancer les commandes ci-dessus pour
créer les fichiers de réponse réels.

## Démarrer et vérifier le service local

Prérequis : Python 3.10+ avec `http.server` et `html.parser` disponibles
(bibliothèque standard ; aucun paquet externe ou extension Expat requis).

```sh
python3 n4/server.py
```

Dans un autre terminal :

```sh
curl -sS 'http://localhost:8000/ws/arrosage?wsdl'
curl -i -sS -X POST 'http://localhost:8000/ws/arrosage' \
  -H 'Content-Type: text/xml; charset=utf-8' \
  --data-binary @n4/exemples/arrosage-requete.xml
curl -i -sS -X POST 'http://localhost:8000/ws/arrosage' \
  -H 'Content-Type: text/xml; charset=utf-8' \
  --data-binary @n4/exemples/arrosage-requete-invalide.xml
```

`DemanderArrosage` valide les identifiants, la durée (1–3 600 secondes) et le
UUID de rejeu. Une même demande rejouée avec les mêmes paramètres renvoie la
même commande ; les paramètres différents produisent une faute `soap:Client`.
Les fautes de validation sont des enveloppes SOAP 1.1 avec HTTP 500. Il s'agit
d'un prototype autonome en mémoire : il ne déclenche pas de vanne et ne remplace
pas l'authentification ni le stockage de l'API Symfony.

Les requêtes et les réponses locales capturées sont dans `exemples/`. Pour
vérifier le contrat et le service :

```sh
xmllint --noout n4/service.wsdl
python3 -S -m unittest discover -s n4 -p 'test_*.py' -v
```

Le serveur utilise un parseur léger de la bibliothèque standard pour accepter
la structure SOAP attendue sans dépendre d'Expat. Il refuse les DTD, entités,
commentaires et champs XML hors du format du contrat.

### Réponse en trois lignes sur le type public

`12345` : réponse SOAP non obtenue dans cet environnement (connexion réinitialisée, HTTP 000).
`abc` : réponse SOAP non obtenue non plus ; le serveur n'a donc pas pu être observé avec cette entrée.
Conclusion : le WSDL déclare `xs:unsignedLong`, mais cette tentative ne permet pas de confirmer son application côté serveur.
