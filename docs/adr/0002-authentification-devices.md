# ADR 0002 — Authentification des objets connectés (devices)

- **Statut :** accepté, pour ce sprint (S8) ; à revoir avant un déploiement réel.
- **Date :** 2026-11-20

## Contexte

Le volet IoT a deux acteurs non humains : la passerelle qui relaie les mesures des capteurs (`ROLE_PASSERELLE`) et l'actionneur d'arrosage qui rend compte de l'exécution d'une commande (`ROLE_ACTIONNEUR`). Comme les maraîchers, ils présentent un jeton Bearer JWT vérifié par `JwtVerifier` ; la question est de savoir comment leur identité est rattachée à **une** serre, pour que le contrôle d'objet (BOLA, API1) s'applique aussi à eux.

## Options considérées

### A. Le device partage le `sub` du maraîcher propriétaire de sa serre

Le jeton de la passerelle ou de l'actionneur porte le même `sub` que celui du maraîcher auquel l'appareil est rattaché, avec un rôle différent (`ROLE_PASSERELLE`/`ROLE_ACTIONNEUR` au lieu de `ROLE_EXPLOITANT`). Le contrôle d'objet (`GreenhouseService::get()`) reste alors unique et identique pour tous les rôles : `ownerId === sub`.

- **Avantages :** un seul mécanisme d'autorisation au niveau objet à écrire, tester et auditer ; aucune colonne ni table supplémentaire ; couvre immédiatement toute la matrice BOLA/BFLA du §4 de `docs/design.md`.
- **Inconvénients :** tous les appareils d'un même maraîcher partagent la même identité objet. Un appareil compromis ne peut agir que sur les serres de son propriétaire (déjà une limite correcte), mais on ne peut pas révoquer *un* appareil précis sans révoquer l'accès de tous les appareils de ce maraîcher (ils dépendent du même jeton/de la même émission).

### B. Une clé d'API par device, stockée hachée, rattachée explicitement à une serre

Chaque passerelle et chaque actionneur reçoit sa propre clé (`X-Api-Key` ou jeton `client_credentials` dédié), enregistrée en base avec l'identifiant de la serre et un hachage de la clé (jamais la clé en clair). Le contrôle d'objet vérifie alors l'enregistrement du device, pas un `sub` partagé.

- **Avantages :** révocation unitaire par appareil (cohérent avec la diapositive S8 : « une clé par device, jamais une clé partagée par toute la flotte »), traçabilité fine, résiste à la perte d'un seul appareil.
- **Inconvénients :** nécessite une table d'enregistrement des devices, un flux de provisionnement, une rotation des clés — hors du périmètre de ce sprint (la contrainte propre du sujet porte sur le volume d'ingestion, pas sur la gestion de flotte de devices).

## Décision

**Option A** pour ce sprint : simple, couvre la matrice BOLA/BFLA exigée par le TP8 avec un seul mécanisme, et reste honnête avec le threat model (`docs/threat-model.md`, menace **T2**), qui marque déjà l'identité par appareil comme un point « à traiter ». Ce choix est documenté explicitement pour qu'il ne soit pas pris pour une négligence : c'est une simplification assumée, pas un oubli.

## Conséquences

- Un appareil compromis n'expose que les serres de son propriétaire, jamais celles d'un autre maraîcher (le contrôle d'objet s'applique normalement).
- Avant un déploiement réel, ou si la menace T2 est priorisée, migrer vers l'**option B** : table `devices` (serre, hachage de clé, date de révocation), un flux de provisionnement, et une vérification dédiée en plus de `JwtVerifier`.
