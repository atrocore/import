/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('import:views/import-configurator-item/fields/name', 'views/fields/enum',
    Dep => Dep.extend({

        listTemplate: 'import:import-configurator-item/fields/name/list',

        setup() {
            this.prepareListOptions();

            Dep.prototype.setup.call(this);

            if (this.model.isNew() && !this.model.get(this.name)) {
                this.model.set(this.name, 'id');
            }

            this.listenTo(this.model, `change:${this.name}`, () => {
                this.model.set('createIfNotExist', false);

                if (this.model.get(this.name) === '_addAttribute') {
                    this.actionSelectAttribute();
                } else if (this.model.get(this.name) === '_addSubtypeField') {
                    this.actionSelectSubtypeField(this.model.previous(this.name));
                } else {
                    this.model.set('entityAttributeId', this.getMetadata().get(['entityDefs', this.model.get('entity'), 'fields', this.model.get(this.name), 'attributeId']));
                }
            });
        },

        prepareListOptions() {
            this.params.options = ['id'];
            this.translatedOptions = { 'id': this.translate('id', 'fields', 'Global') };

            let entity = this.model.get('entity');
            let hasAttribute = this.getMetadata().get(`scopes.${entity}.hasAttribute`);
            let hasSubtypeFields = this.getMetadata().get(`scopes.${entity}.hasSubtypeFields`);

            let notAvailableTypes = [
                'address',
                'attachmentMultiple',
                'currencyConverted',
                'linkParent',
                'personName',
                'autoincrement'
            ];

            let notAvailableFieldsList = [
                'createdAt',
                'modifiedAt'
            ];

            if (hasAttribute || hasSubtypeFields) {
                this.params.groupOptions = [];

                if (hasAttribute) {
                    this.params.groupOptions.push({
                        name: "attributes",
                        options: ['_addAttribute']
                    });
                    this.params.options.push('_addAttribute');
                    this.translatedOptions['_addAttribute'] = this.translate('_addAttribute', 'labels', 'ImportConfiguratorItem');
                }

                if (hasSubtypeFields) {
                    this.params.groupOptions.push({
                        name: "subtypeFields",
                        options: ['_addSubtypeField']
                    });
                    this.params.options.push('_addSubtypeField');
                    this.translatedOptions['_addSubtypeField'] = this.translate('_addSubtypeField', 'labels', 'ImportConfiguratorItem');
                }

                this.params.groupOptions.push({
                    name: "fields",
                    options: []
                });
            }

            $.each(this.getMetadata().get(['entityDefs', entity, 'fields'], {}), (field, fieldDefs) => {
                if (!fieldDefs.disabled && !notAvailableFieldsList.includes(field) && !notAvailableTypes.includes(fieldDefs.type) && !fieldDefs.importDisabled) {
                    this.params.options.push(field);
                    this.translatedOptions[field] = this.translate(field, 'fields', entity);

                    if (this.params.groupOptions) {
                        let group = 'fields';
                        if (hasAttribute && fieldDefs.attributeId) {
                            group = 'attributes';
                        } else if (hasSubtypeFields && fieldDefs.subtype) {
                            group = 'subtypeFields';
                        }
                        this.getGroup(group).options.push(field);
                    }
                }
            })

            this.params.options.sort((a, b) => {
                return this.translatedOptions[a].localeCompare(this.translatedOptions[b])
            });
        },

        actionSelectAttribute() {
            const scope = 'Attribute';
            const viewName = this.getMetadata().get(['clientDefs', scope, 'modalViews', 'select']) || 'views/modals/select-records';

            let entity = this.model.get('entity');

            this.notify('Loading...');
            this.createView('dialog', viewName, {
                scope: scope,
                multiple: false,
                createButton: false,
                massRelateEnabled: false,
                boolFilterList: ['onlyForEntity'],
                boolFilterData: {
                    onlyForEntity: entity
                },
                allowSelectAllResult: false,
            }, dialog => {
                dialog.render();
                this.notify(false);
                dialog.once('select', model => {
                    this.wait(true);
                    this.notify('Loading...');
                    this.ajaxGetRequest('Attribute/attributesDefs', {
                        entityName: entity,
                        attributesIds: [model.id]
                    }, { async: false }).success(res => {
                        $.each(res, (field, fieldDefs) => {
                            if (!fieldDefs.importDisabled) {
                                this.params.options.push(field);
                                this.translatedOptions[field] = fieldDefs.label;

                                this.getMetadata().data.entityDefs[entity].fields[field] = fieldDefs;
                                this.getLanguage().data[entity].fields[field] = fieldDefs.label;

                                this.getGroup('attributes').options.push(field);
                                this.originalOptionList = this.params.options;
                                if (this.model.get(this.name) === '_addAttribute') {
                                    this.model.set(this.name, field);
                                }
                            }
                        });

                        this.model.set('entityAttributeId', model.id);
                        this.model.set('entityAttributeName', model.get('name'));

                        this.wait(false);
                        this.notify(false);

                        this.clearView('dialog');

                        this.reRender();
                    })
                });
            });
        },

        getGroup(name) {
            return this.params.groupOptions.find(group => group.name === name);
        },

        /**
         * A field of a subtype is imported on the supertype under the name "<Subtype>_<field>". If no field is selected,
         * the previous one is kept.
         */
        actionSelectSubtypeField(previous) {
            const entity = this.model.get('entity');

            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-subtype-field', {
                entityName: entity
            }, dialog => {
                dialog.render();
                this.notify(false);

                dialog.once('add', items => {
                    this.clearView('dialog');

                    const name = items[0].name;
                    const fieldDefs = this.getSubtypeFieldDefs(name);
                    if (!fieldDefs) {
                        this.model.set(this.name, previous);
                        return;
                    }

                    this.getMetadata().data.entityDefs[entity].fields[name] = fieldDefs;

                    if (!this.params.options.includes(name)) {
                        this.params.options.push(name);
                        this.translatedOptions[name] = this.translate(name, 'fields', entity);
                        this.getGroup('subtypeFields').options.push(name);
                        this.originalOptionList = this.params.options;
                    }

                    this.model.set(this.name, name);
                    this.reRender();
                });

                dialog.once('close', () => {
                    this.clearView('dialog');
                    this.model.set(this.name, previous);
                });
            });
        },

        /**
         * The defs of a field of a subtype imported on the supertype under the name "<Subtype>_<field>", as the server
         * gives them. Null if the field cannot be imported.
         */
        getSubtypeFieldDefs(name) {
            const pos = name.indexOf('_');
            const subtype = name.slice(0, pos);
            const field = name.slice(pos + 1);

            const defs = this.getMetadata().get(['entityDefs', subtype, 'fields', field]);
            if (!defs || defs.importDisabled) {
                return null;
            }

            const fieldDefs = Espo.Utils.cloneDeep(defs);
            delete fieldDefs.view;
            delete fieldDefs.conditionalProperties;
            delete fieldDefs.required;
            delete fieldDefs.default;
            delete fieldDefs.readOnly;

            fieldDefs.entity = fieldDefs.entity || this.getMetadata().get(['entityDefs', subtype, 'links', field, 'entity']);
            fieldDefs.name = name;
            fieldDefs.subtype = subtype;
            fieldDefs.subtypeField = field;

            return fieldDefs;
        },

        data() {
            let data = Dep.prototype.data.call(this);

            if (this.mode === 'list') {
                data.isRequired = !!this.getMetadata().get(['entityDefs', this.model.get('entity'), 'fields', this.model.get('name'), 'required']);
                data.extraInfo = this.getExtraInfo();
            }

            return data;
        },

        getValueForDisplay() {
            let name = this.model.get('name');

            if (this.mode !== 'list') {
                return name;
            }

            return this.translate(name, 'fields', this.model.get('entity'));

        },

        getExtraInfo() {
            let extraInfo = null;

            let type = this.getMetadata().get(['entityDefs', this.model.get('entity'), 'fields', this.model.get('name'), 'type']);
            if (['file', 'link', 'linkMultiple', 'measure'].includes(type)) {
                let entityName = this.getMetadata().get(['entityDefs', this.model.get('entity'), 'fields', this.model.get('name'), 'entity']) || this.getMetadata().get(['entityDefs', this.model.get('entity'), 'links', this.model.get('name'), 'entity']);
                if (type === 'file') {
                    entityName = 'File'
                }
                if (type === 'measure') {
                    entityName = 'Unit'
                }
                let translated = [];
                this.model.get('importBy').forEach(field => {
                    if (field.endsWith('Id')) {
                        translated.push(this.translate(field.slice(0, -2), 'fields', entityName) + ` (${this.translate('id', 'fields', 'Global')})`);
                    } else {
                        translated.push(this.translate(field, 'fields', entityName));
                    }
                });
                extraInfo = `<span class="text-muted small">${this.translate('importBy', 'fields', 'ImportConfiguratorItem')}: ${translated.join(', ')}</span>`;
                if ((type === 'linkMultiple' || type === 'array' || type === 'multiEnum') && this.model.get('replaceArray')) {
                    extraInfo += `<br><span class="text-muted small">${this.translate('replaceArray', 'fields', 'ImportConfiguratorItem')}</span>`;
                }
            }

            if (this.model.get('createIfNotExist')) {
                extraInfo += `<br><span class="text-muted small">${this.translate('createIfNotExist', 'fields', 'ImportConfiguratorItem')}</span>`;
            }

            return extraInfo;
        },

        listInlineEditModeEnabled() {
            return false;
        }

    })
);