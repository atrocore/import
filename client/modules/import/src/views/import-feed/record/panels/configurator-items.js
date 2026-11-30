/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore UG (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('import:views/import-feed/record/panels/configurator-items', 'views/record/panels/relationship',
    Dep => Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            this.collection.importFeedModel = this.model;
            this.listenTo(this.model, 'change:format', () => {
                this.collection.importFeedModel = this.model;
            });

            this.listenTo(this.collection, 'update', () => {
                this.collection.forEach(model => {
                    if (model.get('entityAttributeId') && model.get('fieldDefs')) {
                        this.getMetadata().data.entityDefs[model.get('entity')].fields[model.get('name')] = model.get('fieldDefs');
                        this.getLanguage().data[model.get('entity')].fields[model.get('name')] = model.get('fieldDefs').label;
                    }

                    // the views of the item take a field of a subtype, named "<Subtype>_<field>", as a field of the entity
                    const fieldDefs = model.get('fieldDefs');
                    if (fieldDefs && fieldDefs.subtype && fieldDefs.name === model.get('name')) {
                        this.getMetadata().data.entityDefs[model.get('entity')].fields[model.get('name')] = fieldDefs;
                    }
                })
            });

            this.listenTo(this.model, 'change:processingType', () => {
                this.reRender();
            });
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            if (this.model.get('processingType') !== 'configurator') {
                this.$el.parent().hide();
            } else {
                this.$el.parent().show();
            }
        },

    })
);