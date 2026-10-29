# Déclaration d’usage des IA génératives

## Outil utilisé
- GitHub Copilot
- Modèle : MAI-Code-1.1-Flash

## Usage
L’outil a été utilisé pour :
- générer les classes du modèle métier (entités, enums, DTO, exceptions),
- proposer les implémentations de repositories Doctrine,
- rédiger les tests TDD repository/entity,
- aider à la configuration Symfony/Doctrine/PHPUnit,
- vérifier la cohérence des migrations et la résolution de diagnostics PHP.

## Partie du travail concernée
- Modèle de données : entités, enums, repositories, DTO, exceptions,
- Tests et validation TDD,
- Configuration de l’environnement PHPUnit et de la base de test,
- Vérification globale de la suite de tests.


## Aide complémentaire utilisée pour la version TP4
- Outil : ChatGPT (OpenAI).
- Usage : revue de conformité par rapport à l'énoncé TP4, proposition et préparation de DTO Symfony validés par Validator, intégration de `MapRequestPayload` sur les opérations CRUD des serres et capteurs, extraction des services métier CRUD, amélioration du gestionnaire RFC 9457, ajout des liens de pagination et rédaction des procédures de test.
- Partie concernée : contrôleur API, DTO d'entrée, services métier, gestionnaire d'exceptions, contrat OpenAPI, configuration et documentation de test.
- Vérification humainedok : installation Composer, tests PHPUnit, démarrage Docker et tests HTTP réels doivent être exécutés avant la remise.