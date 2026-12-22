import Component from '@glimmer/component';
import { countComments } from '@fleetbase/ember-ui/utils/comment-list';

/** All that the team wrote about an order, beside it. */
export default class OrderDetailsCommentsFlyoutComponent extends Component {
    get count() {
        return countComments(this.args.comments.comments);
    }
}
