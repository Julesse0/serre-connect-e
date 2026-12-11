# ADR 0003 — Clés d'API des devices, ingestion idempotente et webhooks signés

- **Statut :** mis en œuvre (S12).
- **Date :** 2026-12-10

## Contexte

Le volet IoT doit accepter la télémétrie de passerelles qui coupent, reprennent et renvoient, et notifier les maraîcheurs. Les passerelles n'ont pas de fournisseur d'identité : elles portent un secret embarqué, qu'il faut pouvoir révoquer une par une (ADR 0002, option B).

## Décisions

### 1. Une clé d'API par device, hachée et révocable

- Clé aléatoire de 256 bits (`dev_<préfixe>_<secret>`), présentée dans `X-Api-Key`. Le serveur ne garde que son **empreinte SHA-256** : le secret est à haute entropie, un hachage lent (bcrypt, Argon2) n'apporterait rien et coûterait du CPU à chaque mesure. La clé n'est affichée qu'une fois.
- Une clé est **bornée à une serre** : la serre visée par le chemin doit être celle de la clé, sinon `404` (BOLA, y compris entre deux serres du même maraîcher), et son seul rôle est `ROLE_PASSERELLE` : elle ne peut ni lire ni administrer.
- Chaque clé a **son propre quota** de débit, pour que 20 passerelles d'un même maraîcher ne se limitent pas entre elles.
- *Écartée :* un JWT longue durée par device. Il faudrait un fournisseur d'identité, et révoquer un jeton avant son expiration exige de toute façon une liste de révocation côté serveur.

### 2. Ingestion idempotente par unicité (capteur, horodatage)

- Contrainte unique `(sensor_id, measured_at)` + `INSERT ... ON CONFLICT DO NOTHING` : un rejeu, même partiel, ne crée rien et ne modifie pas la valeur déjà stockée (la première écriture fait foi). Le lot reste atomique et la réponse indique `accepted` et `duplicates`.
- L'horodatage du device est conservé, un horodatage serveur (`received_at`) est ajouté : le serveur reste l'arbitre quand l'horloge du device dérive.
- Traitement synchrone en une requête SQL : la réponse est `201`, pas `202`. Un `202` n'aurait de sens qu'avec une file de traitement différé, ce qui n'apporte rien à ce volume (40 mesures par minute et par passerelle).
- Le plafond reste de **5 000 mesures** par lot (contrat v1 déjà publié et testé) ; le TP donne 500 en exemple. Une passerelle de 20 capteurs toutes les 30 s en envoie 40 par minute : la limite n'est atteinte qu'après une très longue coupure, et le simulateur découpe sa file en lots de 500.

### 3. Webhooks signés, livrés par une boîte d'envoi

- **Signature :** HMAC-SHA256 de `<horodatage>.<corps brut>` dans `Webhook-Signature: t=…,v1=…`. L'horodatage est signé et le récepteur refuse un écart de plus de 5 minutes : un message capturé ne peut pas être rejoué plus tard. Chaque tentative est re-signée avec son propre horodatage ; `Webhook-Id` reste fixe pour dédoublonner côté récepteur.
- **Boîte d'envoi (outbox) :** un événement est d'abord enregistré (`webhook_delivery`) dans la même requête que sa cause ; un worker (`app:webhooks:deliver`) l'envoie ensuite. Une requête d'ingestion ne dépend donc jamais de la disponibilité du serveur d'un abonné. Retries à backoff exponentiel avec gigue (≈ 10 s, 20 s, 40 s, 80 s, 160 s), 6 tentatives, journal de chaque tentative.
- **Réservation :** chaque livraison est réservée par un `UPDATE` conditionnel avant son envoi (deux workers ne l'envoient pas ensemble), un abonné qui échoue est mis de côté pour le reste de la passe, et un abonnement occupe au plus 10 livraisons par passe : un abonné lent ne retarde pas les autres.
- **Anti-SSRF (correctif S9) :** `https` obligatoire, pas d'identifiants dans l'URL, refus des adresses privées, locales, réservées, multicast, IPv4 écrites en décimal ou hexadécimal, et des noms qui se résolvent vers elles. Le contrôle est refait à chaque connexion (`NoPrivateNetworkHttpClient`, qui voit l'adresse réellement jointe) pour résister à un DNS qui changerait après l'inscription ; les redirections ne sont pas suivies. `WEBHOOK_ALLOW_PRIVATE_TARGETS=1` ne sert qu'aux démonstrations locales.
- **Alerte d'humidité :** au plus une notification par abonné et par 15 minutes, pour qu'un capteur qui reste sec ne déclenche pas une alerte à chaque lot.

## Limites connues

- Le secret de signature d'un abonnement est stocké **en clair** en base : un HMAC exige de le relire. Une mise en production devrait le chiffrer avec une clé hors base (KMS) et offrir une rotation (deux secrets valides pendant la transition).
- Pas de rotation de clé d'API : on en crée une nouvelle, puis on révoque l'ancienne.
- Le worker de livraison est un processus à part, à superviser (`docker compose --profile webhooks up -d webhook-worker`).
- Livraison *au moins une fois* : un abonné doit dédoublonner sur `Webhook-Id`.
