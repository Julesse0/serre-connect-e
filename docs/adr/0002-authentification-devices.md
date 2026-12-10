# ADR 0002 — Authentification des objets connectés (devices)

- **Statut :** option B mise en œuvre pour les actionneurs (S9) ; l'émission des jetons reste à la charge du fournisseur d'identité.
- **Date :** 2026-11-20

## Contexte

Le volet IoT a deux acteurs non humains : la passerelle qui relaie les mesures des capteurs (`ROLE_PASSERELLE`) et l'actionneur d'arrosage qui rend compte de l'exécution d'une commande (`ROLE_ACTIONNEUR`). Comme les maraîchers, ils présentent un jeton Bearer JWT vérifié par `JwtVerifier` ; la question est de savoir comment leur identité est rattachée à **une** serre, pour que le contrôle d'objet (BOLA, API1) s'applique aussi à eux.

## Options considérées

### A. Le device partage le `sub` du maraîcher propriétaire de sa serre

Le jeton de la passerelle ou de l'actionneur porte le même `sub` que celui du maraîcher auquel l'appareil est rattaché, avec un rôle différent (`ROLE_PASSERELLE`/`ROLE_ACTIONNEUR` au lieu de `ROLE_EXPLOITANT`). Le contrôle d'objet (`GreenhouseService::get()`) reste alors unique et identique pour tous les rôles : `ownerId === sub`.

- **Avantages :** un seul mécanisme d'autorisation au niveau objet à écrire, tester et auditer ; aucune colonne ni table supplémentaire ; couvre immédiatement toute la matrice BOLA/BFLA du §4 de `docs/design.md`.
- **Inconvénients :** tous les appareils d'un même maraîcher partagent la même identité objet. Un appareil compromis ne peut agir que sur les serres de son propriétaire (déjà une limite correcte), mais on ne peut pas révoquer *un* appareil précis sans révoquer l'accès de tous les appareils de ce maraîcher (ils dépendent du même jeton/de la même émission).

### B. Une identité distincte par device, rattachée explicitement à une serre

Chaque passerelle et chaque actionneur reçoit une identité distincte rattachée à une serre. Pour les actionneurs, le JWT garde le `sub` du propriétaire et inclut `device_id`, l'identifiant d'une ligne `Actuator` active; le serveur vérifie cette correspondance pour chaque lecture ou mise à jour de commande. L'authentification cryptographique reste portée par le JWT RS256 vérifié par `JwtVerifier`.

- **Avantages :** révocation unitaire, portée limitée à un actionneur, ré-enrôlement avec un nouvel identifiant et protection contre le rejeu d'une même transition de statut.
- **Limites :** la création/révocation est administrée par l'exploitant; le fournisseur d'identité externe doit garantir qu'un `device_id` n'est émis que pour l'appareil correspondant et protéger/renouveler ses clés de signature.

## Décision

**Option B** pour les actionneurs : chaque jeton `ROLE_ACTIONNEUR` doit porter un `device_id` valide. L'accès aux commandes et à la consigne est limité à l'actionneur actif de la serre; sa révocation est persistée en base, et toute répétition de transition est refusée. La passerelle reste distincte par rôle et ne peut pas mettre à jour les commandes.

## Conséquences

- Un actionneur compromis ne peut lire ou modifier que ses propres commandes et l'exploitant peut le révoquer sans couper les autres appareils de sa serre.
- L'émission et la rotation cryptographique des JWT restent à intégrer avec le fournisseur d'identité de production; la commande de développement émet uniquement des jetons de test.
