import Component from '@glimmer/component';

/**
 * A geocoding provider's settings as rows of a settings section, one per field
 * of its schema (see utils/geocoder-settings). `@onChange` is given the field's
 * key and the input event; `@onRemoveSecret` the key of a saved secret to
 * remove, since a saved secret is never sent to the console.
 */
export default class GeocoderProviderFieldsComponent extends Component {}
