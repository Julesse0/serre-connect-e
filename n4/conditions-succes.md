# Conditions de succès du projet SOA

## Les 3 risques majeurs dans notre cas

1. **Un propriétaire de serre qui n'est pas une vraie donnée de référence.**
   - **Constat :** `ownerId` n'est qu'une copie du `sub` du jeton. Il n'existe aucun registre des exploitants, et le jeton de développement crée des serres au nom de `dev-exploitant-1`.
   - **Risque :** Parc de serres est le service dont tous dépendent, et toute la sécurité (404 pour une serre d'autrui) repose sur ce champ. Une serre peut donc devenir orpheline, ou rester impossible à transférer à un autre exploitant.
   - **Aggravant :** supprimer une serre efface en cascade 13 mois de mesures (jusqu'à 57 600 par jour).
2. **Un double arrosage ou un arrosage cru réussi.**
   - **Constat :** pendant la transition, deux chemins créent des commandes. La route REST `POST /irrigation-commands` n'a pas de `requestId`, alors que le service SOAP `DemanderArrosage` en a un, mais son prototype ne le garde qu'en mémoire.
   - **Risque :** un client qui rejoue après une réponse perdue peut lancer deux arrosages. Un client qui prend `pending` pour une confirmation peut croire la serre arrosée alors que l'actionneur est hors ligne.
3. **Des contrats qui divergent.**
   - **Constat :** la dérive a déjà commencé.
     - La cartographie annonce les fautes `SerreIntrouvable`, `AccesRefuse` et `ActionneurIndisponible`, mais le WSDL 1.0 et `server.py` renvoient `SerreInvalide` et ne connaissent pas les deux autres.
     - Trois contrats coexistent : `openapi.yaml`, `openapi-v2.yaml` et `service.wsdl`.
   - **Risque :** sans catalogue tenu à jour, les consommateurs (portail, passerelles, actionneurs, partenaires) codent contre des fautes qui n'existent pas.

## Ce que nous exigeons en entrée

| Exigence | Concrètement |
|---|---|
| **Sponsor** | Le responsable d'exploitation du réseau de serres. Il arbitre l'ordre de la trajectoire, valide les niveaux de service (99,9 % pour Parc de serres) et finance la gateway et le serveur d'autorisation. Il impose aussi aux équipes terrain le passage des actionneurs au nouveau contrat. |
| **Données de référence nettoyées** | <ul><li>Une liste des exploitants avec un identifiant stable, et chaque serre rattachée à l'un d'eux. Aucune serre ne doit rester au nom de `dev-exploitant-1` ou d'un compte de test.</li><li>Un inventaire des capteurs et actionneurs : `hardwareId` unique, serre de rattachement vérifiée sur site, actionneurs hors service révoqués.</li><li>Les mesures datées dans le futur repérées et corrigées.</li></ul> Ce nettoyage est une condition pour sortir Parc de serres de Symfony (étape 3). |
| **Catalogue** | Le dossier `n4/` sert de catalogue : la cartographie, une fiche par service (même gabarit, propriétaire nommé par son rôle) et les liens vers les contrats. Un service absent du catalogue n'est pas publié sur la gateway. |
| **Revue des contrats** | Toute modification de `openapi*.yaml` ou de `service.wsdl` passe par une pull request relue par le propriétaire technique et par un représentant des consommateurs. La CI bloque la fusion en cas d'échec :<ul><li>Spectral et `oasdiff` pour les contrats REST, déjà en place ;</li><li>`xmllint` et `test_service.py` pour le WSDL, **à ajouter** : ils ne tournent aujourd'hui qu'en local.</li></ul> La fiche et le contrat changent dans le même commit. |
| **Versioning** | <ul><li>Les ajouts sont compatibles : nouvelles opérations, nouveaux codes de faute, champs optionnels.</li><li>Toute rupture crée une nouvelle version : `/v2` côté REST, namespace `urn:serre-connectee:arrosage:v2` côté SOAP.</li><li>Ancienne et nouvelle versions coexistent pendant 6 mois au moins, avec les en-têtes `Deprecation` et `Sunset`. `/v1` prend fin le 17/11/2027.</li></ul> |
