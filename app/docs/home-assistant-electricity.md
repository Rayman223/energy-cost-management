# Envoyer un relevé électrique de Home Assistant à Energy Cost Management

Cette automatisation relève une fois par jour l’index cumulé d’un compteur électrique et l’envoie à Energy Cost Management. On peut ensuite retrouver les relevés dans l’application et suivre ses coûts avec sa propre grille tarifaire. Pour calculer le coût moyen TTC à partir d’une facture sans créer de compte, voir le [guide du kWh](https://energy-cost.eu/guides/kwh-price?lang=fr).

## Préparer le compteur et le jeton

1. Dans Home Assistant, identifiez le capteur qui mesure l’**index cumulé de prélèvement du réseau en kWh**. Dans l’exemple, il s’appelle `sensor.compteur_index_prelevement`. Un capteur de puissance instantanée s’exprime en W ou kW. Utilisez l’index en kWh pour cette automatisation.
2. Dans Energy Cost Management, vérifiez que le compteur électrique existe. Ce scénario utilise le registre mono-horaire `import_t1`, qui correspond aussi au registre heures pleines d’un compteur à deux registres.
3. Dans **Mon compte → Jetons API**, créez un jeton d’ingestion dédié. Ajoutez les entrées suivantes à `secrets.yaml` dans le dossier de configuration de Home Assistant. Remplacez le jeton d’exemple et adaptez l’URL si vous utilisez une instance auto-hébergée.

```yaml
ecm_electricity_url: "https://energy-cost.eu/api?action=ingest_electricity"
ecm_electricity_authorization: "Bearer mec_REMPLACER_PAR_VOTRE_JETON"
```

## Déclarer la commande et vérifier le premier envoi

Ajoutez le bloc suivant à `configuration.yaml`, sous la clé `rest_command` si elle existe déjà. Rechargez la configuration des commandes REST ou redémarrez Home Assistant.

```yaml
rest_command:
  ecm_electricity:
    url: !secret ecm_electricity_url
    method: POST
    headers:
      authorization: !secret ecm_electricity_authorization
    content_type: "application/json"
    payload: >-
      {{ {"timestamp": reading_at, "import_t1": index_kwh | float} | to_json }}
```

Si le compte gère plusieurs compteurs électriques, ajoutez `"meter_id": 12` dans l’objet JSON de `payload` et remplacez `12` par l’identifiant du compteur cible.

Dans **Outils de développement → Actions**, lancez cette commande sur un compteur de test, à un horodatage libre de sa grille de relevés. Les valeurs sont fictives.

```yaml
action: rest_command.ecm_electricity
data:
  reading_at: "2026-01-15T12:00:00+01:00"
  index_kwh: 1234.5
```

Dans la réponse de l’action, vérifiez le statut HTTP **200** et le contenu `{"ok":true,"received":1,"inserted":1}`. La valeur **1 234,5 kWh** doit apparaître dans **Saisir mes index** dans l’historique du compteur électrique. En renvoyant exactement le même exemple, `received` vaut toujours `1` et `inserted` vaut `0`.

## Automatiser le relevé quotidien

Créez une automatisation dans l’éditeur YAML de Home Assistant. Remplacez le nom du capteur par le vôtre. Le déclenchement à 23 h 55 utilise le fuseau horaire de Home Assistant.

```yaml
alias: Envoyer l’index électrique à Energy Cost Management
triggers:
  - trigger: time
    at: "23:55:00"
variables:
  electricity_index: "{{ states('sensor.compteur_index_prelevement') }}"
conditions:
  - condition: template
    value_template: "{{ is_number(electricity_index) and electricity_index | float >= 0 }}"
actions:
  - action: rest_command.ecm_electricity
    data:
      reading_at: "{{ now().isoformat(timespec='seconds') }}"
      index_kwh: "{{ electricity_index }}"
    response_variable: ecm_response
  - condition: template
    value_template: "{{ ecm_response.status == 200 and ecm_response.content.ok | default(false) }}"
mode: single
```

L’automatisation ignore les capteurs indisponibles. Consultez la trace de l’automatisation pour contrôler le statut HTTP et le compteur `inserted`. Un statut `401` indique un problème de jeton. Pour un statut `422`, lisez le détail de la réponse et vérifiez notamment le compteur cible, l’horodatage et l’index.

[Guide de l’API Energy Cost Management](https://energy-cost.eu/api-guide?lang=fr) · [Commandes REST Home Assistant](https://www.home-assistant.io/integrations/rest_command/) · [Fichier de secrets Home Assistant](https://www.home-assistant.io/docs/configuration/secrets/)
