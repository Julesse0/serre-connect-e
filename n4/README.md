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

# TP S15 — Architecture logique, fiches de service, conditions de succès

| Livrable | Contenu |
|---|---|
| [`architecture-logique.md`](architecture-logique.md) | Diagramme Mermaid (consommateurs, API gateway, couches processus/tâche, métier et utilitaire, API Symfony encapsulée en pointillés), les 2 flux principaux (remontée des mesures, arrosage manuel), l'analyse de dépendances (Parc de serres) et la trajectoire en 6 étapes |
| [`fiches/arrosage.md`](fiches/arrosage.md) | Le service exposé en S14, aligné sur `service.wsdl` et `server.py` |
| [`fiches/parc-de-serres.md`](fiches/parc-de-serres.md) | Le service métier source de vérité de la donnée de référence « serre et propriétaire » |
| [`fiches/observations.md`](fiches/observations.md) | Ingestion des mesures, dimensionnée sur 20 capteurs × 1 mesure toutes les 30 s |
| [`conditions-succes.md`](conditions-succes.md) | Les 3 risques propres au projet et les exigences d'entrée (sponsor, données de référence, gouvernance) |

Les fiches suivent les mêmes rubriques :
- identité, rôle, source de vérité et propriétaire (désigné par son rôle) ;
- consommateurs, contrat, niveau de service chiffré et sécurité ;
- dépendances, erreurs et rejeu, versioning, supervision.

## Relecture de cohérence

- **Cartographie → architecture.** Les 6 services de la cartographie figurent dans le diagramme :
  - Parc de serres, Équipements, Observations, Consigne d'humidité et Arrosage, en couche métier ;
  - Analyse des conditions, en couche tâche.

  Les 3 services utilitaires (Identité et jetons, Notification, Journal de sécurité) sont ajoutés, car ils existent déjà dans l'API Symfony (S8, S9 et S12).
- **Fiche Arrosage → WSDL.** Les éléments suivants sont identiques dans la fiche et dans `service.wsdl` :
  - le namespace `urn:serre-connectee:arrosage`, l'adresse `http://localhost:8000/ws/arrosage`, l'opération `DemanderArrosage` et son `soapAction` ;
  - les bornes de `serreId` (1 à 999 999 999), de `dureeSecondes` (1 à 3 600) et le motif UUID de `requestId` ;
  - la sortie (`commandeId`, `actionneurId`, `etat=pending`, `creeLe`) et la faute `DemanderArrosageFault` (`code`, `message`).

  Les codes de faute listés sont ceux que `server.py` renvoie réellement.
- **Écart relevé et traité.** La cartographie (§5, rédigée avant S14) annonçait les fautes `SerreIntrouvable`, `AccesRefuse`, `ActionneurIndisponible` et `ServiceIndisponible`, ainsi que les opérations `ConsulterArrosage` et `SignalerExecution`. Le WSDL 1.0 ne les contient pas. La fiche les classe comme « prévues en 1.1 », sans rupture de contrat. Cet écart est aussi le risque 3 de `conditions-succes.md`.
- **Fiches Parc de serres et Observations → contrat.** Ces deux services n'ont pas de WSDL : ils sont encapsulés derrière les routes REST de `openapi.yaml`. Leurs codes d'erreur (400, 401, 403, 404, 413, 429) et leurs limites viennent du code : 50 éléments par page par défaut et 100 au maximum, 5 000 mesures par lot, 50 clés d'API par serre.
