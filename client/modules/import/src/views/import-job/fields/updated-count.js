/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('import:views/import-job/fields/updated-count', 'import:views/fields/int-with-link-to-list',
    Dep => Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            this.listScope = this.model.get('entityName');
        },

        getSearchFilter() {
            let nameHash = {};
            nameHash[this.model.id] = this.model.get('number');

            return {
                textFilter: '',
                primary: null,
                presetName: null,
                bool: {},
                queryBuilder: {
                    condition: 'AND',
                    rules: [
                        {
                            id: 'filterUpdateImportJob',
                            field: 'filterUpdateImportJob',
                            type: 'string',
                            operator: 'in',
                            value: [this.model.id],
                            data:{
                                nameHash: {
                                    [this.model.id]: this.model.get('number')
                                }
                            }
                        }
                    ],
                    valid: true
                },
                queryBuilderApplied: true
            };
        }

    })
);
