import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

export default class ManagementCustomersIndexDetailsVirtualController extends Controller {
    @tracked view;
    queryParams = ['view'];
}
