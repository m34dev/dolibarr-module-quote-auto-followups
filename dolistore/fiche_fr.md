Titre : Relance automatique devis

Description courte :
Relancez automatiquement vos devis par email, avec le PDF en pièce jointe, selon le calendrier de votre choix. Les relances s'arrêtent dès que le devis est signé, refusé, facturé ou expiré. Chaque envoi est enregistré dans l'agenda du devis.

========================================================================

# Relances automatiques des propositions commerciales

**Fonctionnalités**
---

Ajoute à Dolibarr des relances automatiques par email pour les propositions commerciales validées. Vous ne laissez plus un devis sans réponse, et vous n'avez plus besoin de suivre les relances à la main.

- Un travail planifié s'exécute toutes les heures. Il envoie un email de relance, avec le **PDF du devis en pièce jointe**, aux contacts du devis qui ont le rôle **« Contact client suivi propale »**.
- Les **délais de relance** se règlent sous forme de liste de jours (par exemple `7,15,30`). Ils sont comptés à partir de la date d'envoi du devis au client, ou à défaut de sa date de validation. Le champ **« Envoyé au client le »** est rempli automatiquement quand le devis est envoyé par email depuis Dolibarr. Vous pouvez aussi le saisir à la main si le devis a été envoyé autrement (autre messagerie, courrier…).
- Les relances **s'arrêtent automatiquement** dans les cas suivants :
  - le devis est signé, refusé ou facturé ;
  - sa date de fin de validité est dépassée ;
  - le nombre maximum de relances est atteint ;
  - la case **« Ne pas relancer »** est cochée sur le devis.
- Une **date de début** est renseignée à l'activation du module. Les anciens devis ne sont donc pas tous relancés d'un coup.
- Plusieurs réglages permettent de **planifier les envois** : nombre maximum d'emails par exécution, plage horaire d'envoi, envoi du lundi au vendredi uniquement.
- L'**expéditeur** peut être l'email de la société, l'email d'envoi par défaut, un profil d'expéditeur ou le commercial qui suit le devis. Une **copie cachée** est possible, vers le commercial ou vers une adresse fixe.
- L'email utilise un **modèle d'email natif de Dolibarr** de type « Propositions commerciales ». Un modèle par défaut est créé à l'activation. Toutes les variables de substitution standard sont disponibles, ainsi que des variables propres au module : numéro de la relance, lien de signature en ligne, date de fin de validité, etc.
- Les **emails peuvent être multilingues** : créez un modèle par langue. Le module choisit la langue du contact, sinon celle du tiers, sinon celle de leur pays. Le PDF joint est généré dans la même langue.
- Un bouton **« Relancer par email »** sur la fiche du devis permet d'envoyer une relance manuellement. La fiche affiche aussi la date de la **prochaine relance**, ou la raison pour laquelle aucune n'est prévue.
- Chaque relance, envoyée ou en échec (contact absent, email invalide…), crée un **événement dans l'Agenda**, lié au devis et au tiers. La dernière erreur apparaît dans le champ **« Dernière erreur de relance »**, que vous pouvez ajouter comme colonne dans la liste des devis.
- Des **permissions dédiées** contrôlent trois actions : voir les informations de relance, relancer manuellement, modifier les paramètres de relance d'un devis.

**Prérequis**
---

- Les modules **Propositions commerciales**, **Agenda** et **Travaux planifiés** doivent être activés, et les travaux planifiés doivent réellement s'exécuter (cron).
- Une adresse email d'émission valide doit être configurée dans Dolibarr.

**Démo**
---

Testez ce module sur notre serveur de démonstration Dolibarr : https://dolidemo.m34d.com

**Compatibilité**
---

- Dolibarr v21 à v24
- PHP >= 7.4

**Langue**
---

Anglais, Français

**Licence**
---

GNU GPL v3

**Support et assistance par M34D**
---

Vous avez un problème d'installation, de configuration, de connexion, etc. ? Contactez-nous et nous vous aiderons : https://m34d.com/contact
