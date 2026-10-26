# Serre connectée

## Membres et référents

| Membre | Rôle de référent |
|---|---|
| Marin Clément | Front (Interface Web) |
| Duhayon Tom | Sécurité |
| Martinez Nicolas | Tests / CI (intégration continue) |
| Hospital Jules | IoT (Internet of Things) / client |

## Sujet

Un réseau de maraîchers suit ses serres à distance et pilote leur arrosage. Les serres mesurent la température ainsi que l’humidité de l’air et du sol, puis transmettent ces mesures à un serveur capable de fournir des historiques agrégés et de recevoir des commandes d’arrosage.

## Périmètre visé

1. Consulter les dernières mesures disponibles pour une serre.
2. Consulter un historique agrégé par heure ou par jour, avec pagination.
3. Définir une consigne d’humidité pour une serre.
4. Déclencher manuellement l’arrosage via l’actionneur associé.
5. Ingérer les mesures par lots et maîtriser le temps de réponse sans renvoyer les données brutes en volume.

Le volet IoT prend en compte jusqu’à 20 capteurs par serre, avec une mesure toutes les 30 secondes, ainsi que la réception de commandes par l’actionneur d’arrosage.

## Stack technique

### Serveur : PHP

Nous choisissons **PHP** pour le serveur, avec **Composer** pour gérer les dépendances.
Cette stack est adaptée à la création d’API HTTP, dispose d’un écosystème mature pour la validation, la sécurité, les tests et la persistance des données, et permet de traiter efficacement les endpoints d’ingestion par lots et d’historique agrégé.
L’architecture pourra s’appuyer sur un framework PHP Symfony selon les besoins du projet, tout en conservant des traitements SQL agrégés côté serveur afin d’éviter l’envoi de 100 000 mesures brutes au client.

### Front-end : React

Nous choisissons **React** pour construire l’interface web de suivi des serres.
React permet de composer l’application à partir de composants réutilisables, de mettre à jour l’affichage des mesures et des consignes efficacement, et de séparer clairement l’interface utilisateur de l’API PHP. Le front-end communiquera avec le serveur via des requêtes HTTP vers les endpoints de mesures, d’historique, de consignes et d’arrosage.

## Entités métier et actions utilisateur

### Entités

- Serre
- Capteur
- Mesure
- Consigne
- Actionneur

### Actions

- Consulter les dernières mesures d’une serre
- Consulter un historique agrégé par heure ou par jour
- Définir une consigne d’humidité
- Déclencher un arrosage manuel
- Envoyer des mesures par lots