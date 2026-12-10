# Threat model — serre connectée

## Périmètre et hypothèses

Le système permet à un exploitant de consulter les mesures d'une serre, régler l'humidité cible et déclencher l'arrosage. L'API Symfony expose les contrats `/v1` et `/v2`; l'implémentation décrite dans le dépôt est `/v1`. Elle utilise un jeton Bearer JWT. PostgreSQL stocke les serres, capteurs, mesures, consignes et commandes. L'interface Web React et les objets connectés sont des clients de l'API. Le transport des objets et leur authentification dédiée restent à définir.

Il n'existe pas dans le périmètre actuel de serveur d'autorisation distinct, de file de messages ou d'abonnés webhook. Ces composants sont indiqués comme futurs/hors périmètre plutôt que supposés déjà présents. Les journaux sont ceux de l'application et de l'infrastructure.

## Diagramme de flux et frontières de confiance

```mermaid
flowchart LR
  subgraph Z1[Zone utilisateur — appareil non maîtrisé]
    App[Application Web / mobile]
    Operator[Exploitant / administrateur]
  end
  subgraph Z2[Zone objets — réseau de serre]
    IoT[Capteurs et actionneur d'arrosage]
  end
  subgraph Z3[Zone serveur — infrastructure de l'équipe]
    API[API Symfony]
    DB[(PostgreSQL)]
    Logs[(Journaux applicatifs et serveur)]
    Queue[(File de commandes — future, non implémentée)]
  end
  subgraph Z4[Zone partenaires — non intégrée]
    Webhook[Partenaires abonnés webhook / développeurs tiers]
  end
  subgraph Z5[Zone identité — absente du déploiement actuel]
    IdP[Serveur d'autorisation — aucun actuellement]
  end

  Operator -->|F1 HTTPS, JWT Bearer| App
  App -->|F2 HTTPS, JWT Bearer| API
  IoT -->|F3 HTTPS, jeton Bearer JWT, identité rattachée au maraîcher propriétaire (S8, voir ADR 0002)| API
  API -->|F4 PostgreSQL/TLS interne, compte de service| DB
  API -->|F5 stdout/syslog, identité du service| Logs
  API -.->|F6 HTTPS, signature/HMAC à définir| Webhook
  API -.->|F7 AMQP/TLS, identité de service à définir| Queue
  IdP -.->|F8 OAuth 2.0/OIDC HTTPS, client enregistré — futur| API
```

Les flux F6 à F8 sont des options futures. L'interface partenaire et le fournisseur d'identité ne sont pas implémentés; la file ne figure pas dans le déploiement courant.

## Menaces STRIDE

Échelle impact et probabilité : 1 faible, 2 moyen, 3 élevé. Priorité = impact × probabilité. Les catégories Top 10 désignent OWASP API Security Top 10 2023.

| # | Flux ou élément | STRIDE | Scénario d'attaque dans le sujet | Risque Top 10 2023 | Impact | Probabilité | Priorité | Contremesure prévue | Statut |
|---|---|---|---|---|---:|---:|---:|---|---|
| **T1 ★** | F2, API / données d'une serre | Élévation de privilèges | Un exploitant remplace `greenhouseId` par celui d'une autre exploitation et lit ses mesures ou modifie sa consigne. | API1 Broken Object Level Authorization | 3 | 3 | **9** | Vérifier l'appartenance à chaque opération objet; tests croisés entre utilisateurs en S9. | **traité (S8)** : `GreenhouseService::get()` compare `ownerId` au `sub` du jeton (404 sinon) ; listes filtrées par propriétaire ; `AuthenticationAuthorizationTest` couvre la lecture, l'écriture, la suppression et les sous-ressources d'un autre exploitant. |
| **T2 ★** | F3, commandes d'arrosage | Falsification | Un capteur compromis rejoue ou forge une commande d'arrosage acceptée comme si elle venait de l'actionneur autorisé. | API2 Broken Authentication | 3 | 3 | **9** | Identité distincte par actionneur, révocation, portée des commandes et rejet des transitions rejouées. | traitée (S9) — les jetons `ROLE_ACTIONNEUR` exigent un `device_id` enregistré; les commandes et la consigne sont limitées à cet actionneur, les mises à jour répétées échouent avec `409`, et l'exploitant peut révoquer immédiatement le device. |
| **T3 ★** | F2, endpoint d'arrosage | Déni de service | Un exploitant ou client compromis soumet en boucle des commandes d'arrosage et épuise les ressources ou inonde une serre. | API4 Unrestricted Resource Consumption | 3 | 3 | **9** | Limite globale par utilisateur authentifié ou par IP publique, `429` et `Retry-After`. | traitée (S9) — 60 requêtes/minute en production; test N+1 vérifie `429` et `Retry-After` |
| T4 | F2, JWT | Usurpation | Un tiers récupère un jeton d'exploitant dans le navigateur ou les journaux puis agit jusqu'à son expiration. | API2 Broken Authentication | 3 | 2 | 6 | TLS, durée courte, stockage client prudent, aucune journalisation du jeton, révocation/rotation. | à traiter |
| T5 | F2, DTO et filtres | Falsification | Un développeur tiers envoie une valeur de consigne ou un état inattendu qui contourne la validation métier. | API3 Broken Object Property Level Authorization | 2 | 2 | 4 | DTO d'écriture dédiés, champs supplémentaires refusés et test d'absence de mutation pour le champ réservé `status`. | traitée — rejet strict et test de non-altération |
| T6 | F4, PostgreSQL | Divulgation | Une fuite de sauvegarde ou un compte DB trop privilégié expose les historiques de température et d'humidité des serres. | API8 Security Misconfiguration | 3 | 2 | 6 | Réseau privé, compte à privilèges minimaux, chiffrement et contrôle d'accès aux sauvegardes. | à traiter |
| T7 | F2, historique paginé | Déni de service | Un exploitant demande une période immense ou des pages volumineuses et force des requêtes agrégées coûteuses. | API4 Unrestricted Resource Consumption | 2 | 3 | 6 | Limites de période, pagination plafonnée et délais d'exécution. | à traiter |
| T8 | F2, paramètres de filtre | Falsification | Un client injecte une expression dans un filtre d'historique et tente de modifier la requête SQL. | hors Top 10 | 3 | 1 | 3 | Requêtes paramétrées, validation de format et tests d'injection. | à traiter |
| T9 | F5, journaux | Répudiation | Un exploitant conteste une commande d'arrosage faute de trace fiable de l'auteur, de l'heure et du résultat. | hors Top 10 | 2 | 2 | 4 | Journal d'audit horodaté, corrélation requête/commande, accès restreint et rétention définie. | à traiter |
| T10 | F2, consigne et commande | Répudiation / altération | Une panne ou une écriture concurrente remplace une consigne sans permettre de retrouver sa version précédente. | hors Top 10 | 2 | 2 | 4 | Contrôle de concurrence ETag/If-Match, historique de changements et événements d'audit. | à traiter |
| T11 | API / configuration | Divulgation | Un défaut de configuration expose les détails d'exception ou secrets de connexion dans une réponse ou un dépôt. | API8 Security Misconfiguration | 3 | 1 | 3 | Réponses d'erreur sans détails internes, secrets hors dépôt, revue de configuration. | à traiter |
| T12 | F6, webhook futur | Falsification | Un développeur tiers fournit une URL contrôlée qui ferait appeler des services internes par le serveur lors d'un webhook. | API7 Server Side Request Forgery | 2 | 1 | 2 | Pas d'URL de destination libre; liste d'autorisation, filtrage réseau et validation DNS si fonction ajoutée. | à traiter |
| T13 | F3, lot de mesures | Altération | Un exploitant injecte des mesures anciennes ou dupliquées pour fausser l'historique agrégé et les décisions d'arrosage. | API6 Unrestricted Access to Sensitive Business Flows | 2 | 2 | 4 | Vérifier l'identité du capteur, horodatage, ordre, doublons et seuils physiques. | à traiter |

Les trois menaces prioritaires **T1, T2 et T3** (priorité 9) sont traitées : T1 par le contrôle d'accès objet S8, T2 par l'identité distincte et révocable des actionneurs ainsi que le rejet du rejeu, et T3 par le rate limiting S9. T5 est également couverte par le rejet strict des champs supplémentaires. Le rate limiting HTTP ne remplace pas un quota métier d'arrosage par serre.
