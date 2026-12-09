<?php

namespace App\DataModel;

use App\DataIter\DataIterMailinglistSubscription;
use App\DataIter\DataIterMailinglist;
use App\DataIter\DataIterMember;
use App\DataModel\DataModelCommissie;
use App\DataModel\DataModelMailinglist;
use App\DataModel\DataModelMember;
use App\Event\MailingListSubscriptionChangedEvent;
use App\Exception\NotFoundException;
use App\Legacy\Database\DataIter;
use App\Legacy\Database\DataIterNotFoundException;
use App\Legacy\Database\DataModel;
use App\Legacy\Database\DatabaseLiteral;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class DataModelMailinglistSubscription extends DataModel
{
    public string $dataiter = DataIterMailinglistSubscription::class;
    public string $table = 'mailinglijsten_abonnementen';
    public string $id = 'abonnement_id';

    public function __construct(
        private DataModelMailinglist $mailinglistModel,
        private DataModelMember $memberModel,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Let others (e.g. the Google Groups sync) know an address was added to or
     * removed from a list.
     */
    private function _dispatch_changed(DataIterMailinglist $list, ?string $email): void
    {
        $this->dispatcher->dispatch(new MailingListSubscriptionChangedEvent($list, $email));
    }

    /**
     * Member iters made from subscription rows only have some of the fields,
     * so get the email address from the database if it is missing.
     */
    private function _member_email(DataIterMember $member): ?string
    {
        if ($member->has_value('email'))
            return $member['email'];

        return $this->memberModel->get_iter($member->get_id())['email'];
    }

    private function _is_opt_out_subscription_id($id, &$list_id = null, &$member_id = null)
    {
        if (preg_match('/^(\d+)\-(\d+)$/', $id, $match))
        {
            $list_id = (int) $match[1];

            $member_id = (int) $match[2];

            return true;
        }

        return false;
    }

    public function get_iter($id)
    {
        if ($this->_is_opt_out_subscription_id($id, $list_id, $member_id))
        {
            $row = $this->db->query_first("
                    SELECT
                        :list_id as mailinglijst_id,
                        :list_id || '-' || l.id as abonnement_id,
                        l.id as lid_id,
                        l.voornaam as naam,
                        l.email,
                        l.id as lid__id,
                        l.voornaam as lid__voornaam,
                        l.tussenvoegsel as lid__tussenvoegsel,
                        l.achternaam as lid__achternaam,
                        l.privacy as lid__privacy
                    FROM
                        leden l
                    LEFT JOIN mailinglijsten_opt_out o ON
                        o.mailinglijst_id = :list_id
                        AND o.lid_id = l.id
                    LEFT JOIN mailinglijsten m ON
                        m.id = :list_id -- This is no beauty, but I need info about the mailing list...
                    WHERE
                        l.id = :member_id
                        AND (
                            (m.has_members and l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW()))
                            or (m.has_contributors and l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW()))
                        )
                        AND (m.has_starting_year IS NULL OR l.beginjaar = m.has_starting_year)
                        AND (o.opgezegd_op > NOW() OR o.opgezegd_op IS NULL) -- filter out the valid opt-outs
            ", false, [':list_id' => $list_id, ':member_id' => $member_id]);

            if ($row === null)
                throw new DataIterNotFoundException($id, $this);

            return $this->_row_to_iter($row);
        }
        else
            return parent::get_iter($id);
    }

    public function get_subscriptions(DataIterMailinglist $lijst)
    {
        switch ($lijst['type'])
        {
            case DataModelMailinglist::TYPE_OPT_IN:
                $rows = $this->db->query(sprintf('
                    SELECT
                        %d as mailinglijst_id,
                        s.abonnement_id,
                        l.id as lid_id,
                        coalesce(l.voornaam, s.naam) as naam,
                        coalesce(l.email, s.email) as email,
                        l.id as lid__id,
                        l.voornaam as lid__voornaam,
                        l.tussenvoegsel as lid__tussenvoegsel,
                        l.achternaam as lid__achternaam,
                        l.privacy as lid__privacy
                    FROM
                        mailinglijsten_abonnementen s
                    JOIN mailinglijsten m ON
                        s.mailinglijst_id = m.id
                    LEFT JOIN leden l ON
                        s.lid_id = l.id
                    WHERE
                        s.mailinglijst_id = %1$d
                        AND (
                            l.id IS NULL
                            OR (m.has_members and l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW()))
                            OR (m.has_contributors and l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW()))
                        )
                        AND (m.has_starting_year IS NULL OR l.beginjaar = m.has_starting_year)
                        AND (s.opgezegd_op > NOW() OR s.opgezegd_op IS NULL)
                    ORDER BY
                        naam ASC',
                    $lijst['id']));
                break;

            case DataModelMailinglist::TYPE_OPT_OUT:
                $rows = $this->db->query(sprintf("
                    SELECT
                        %1\$d as mailinglijst_id,
                        '%1\$d-' || l.id as abonnement_id,
                        l.id as lid_id,
                        l.voornaam as naam,
                        l.email,
                        l.id as lid__id,
                        l.voornaam as lid__voornaam,
                        l.tussenvoegsel as lid__tussenvoegsel,
                        l.achternaam as lid__achternaam,
                        l.privacy as lid__privacy
                    FROM
                        leden l
                    LEFT JOIN mailinglijsten_opt_out o ON
                        o.mailinglijst_id = %1\$d
                        AND o.lid_id = l.id
                    LEFT JOIN mailinglijsten m ON
                        m.id = %1\$d -- This is no beauty, but I need info about the mailing list...
                    WHERE
                        (
                            (m.has_members and l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW()))
                            or (m.has_contributors and l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW()))
                        )
                        AND (m.has_starting_year IS NULL OR l.beginjaar = m.has_starting_year)
                        AND (o.opgezegd_op > NOW() OR o.opgezegd_op IS NULL) -- filter out the valid opt-outs
                    UNION SELECT -- union the guest subscriptions
                        %1\$d as mailinglijst_id,
                        g.abonnement_id,
                        NULL as lid_id,
                        g.naam,
                        g.email,
                        NULL as lid__id,
                        NULL as lid__voornaam,
                        NULL as lid__tussenvoegsel,
                        NULL as lid__achternaam,
                        NULL as lid__privacy
                    FROM
                        mailinglijsten_abonnementen g
                    WHERE
                        g.mailinglijst_id = %1\$d
                        AND (g.opgezegd_op > NOW() OR g.opgezegd_op IS NULL)
                    ORDER BY
                        naam ASC",
                    $lijst['id']));
                break;

            default:
                throw new \LogicException('Invalid list type');
        }

        return $this->_rows_to_iters($rows);
    }

    public function get_reach(DataIterMailinglist $lijst, $partition_by = null)
    {
        if ($partition_by === null)
            $partition_field = 'NULL';

        elseif ($partition_by == 'leeftijd')
            $partition_field = '(EXTRACT(YEAR FROM CURRENT_TIMESTAMP) - EXTRACT(YEAR FROM l.geboortedatum))';

        elseif ($partition_by == 'type')
            $partition_field = "
                CASE
                    WHEN (l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW())) THEN 'Member'
                    WHEN (l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW())) THEN 'Contributor'
                    ELSE 'Other'
                END
            ";

        elseif ($partition_by == 'committee_count')
            $partition_field = '(
                SELECT
                    COUNT(committee_id)
                FROM
                    committee_members
                LEFT JOIN commissies ON
                    commissies.id = committee_members.committee_id
                WHERE
                    member_id = l.id
                    AND commissies.type = ' . DataModelCommissie::TYPE_COMMITTEE . '
                    AND commissies.hidden != 1
                )';

        else {
            if (!DataIterMember::has_field($partition_by))
                throw new \InvalidArgumentException("Invalid partition_by field: $partition_by not in DataIterMember::fields()");
            $partition_field = 'l.' . $partition_by;
        }

        switch ($lijst['type'])
        {
            case DataModelMailinglist::TYPE_OPT_IN:
                $rows = $this->db->query(sprintf('
                    SELECT
                        cast(%s as text) as partition_group,
                        COUNT(s.abonnement_id) as cnt
                    FROM
                        mailinglijsten_abonnementen s
                    JOIN mailinglijsten m ON
                        s.mailinglijst_id = m.id
                    LEFT JOIN leden l ON
                        s.lid_id = l.id
                    WHERE
                        s.mailinglijst_id = %d
                        AND (
                            l.id IS NULL
                            OR (m.has_members and l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW()))
                            OR (m.has_contributors and l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW()))
                        )
                        AND (m.has_starting_year IS NULL OR l.beginjaar = m.has_starting_year)
                        AND (s.opgezegd_op > NOW() OR s.opgezegd_op IS NULL)
                    GROUP BY
                        partition_group',
                    $partition_field,
                    $lijst['id']));
                break;

            case DataModelMailinglist::TYPE_OPT_OUT:
                $rows = $this->db->query(sprintf('
                        SELECT
                            u.partition_group,
                            SUM(u.cnt) as cnt
                        FROM
                        (
                            SELECT
                                CAST(%1$s as text) as partition_group,
                                COUNT(l.id) as cnt
                            FROM
                                leden l
                            LEFT JOIN mailinglijsten_opt_out o ON
                                o.mailinglijst_id = %2$d AND o.lid_id = l.id
                            LEFT JOIN mailinglijsten m ON
                                m.id = %2$d -- This is no beauty, but I need info about the mailing list...
                            WHERE
                                (
                                    (m.has_members and l.member_from < NOW() and (l.member_till IS NULL OR l.member_till > NOW()))
                                    or (m.has_contributors and l.donor_from < NOW() and (l.donor_till IS NULL OR l.donor_till > NOW()))
                                )
                                AND (m.has_starting_year IS NULL OR l.beginjaar = m.has_starting_year)
                                AND (o.opgezegd_op > NOW() OR o.opgezegd_op IS NULL)
                            GROUP BY
                                partition_group
                            UNION
                            SELECT
                                CAST(%1$s as text) as partition_group,
                                COUNT(g.abonnement_id)
                            FROM
                                mailinglijsten_abonnementen g
                            LEFT JOIN leden l ON
                                l.id = g.lid_id
                            WHERE
                                g.mailinglijst_id = %2$d
                                AND (g.opgezegd_op > NOW() OR g.opgezegd_op IS NULL)
                            GROUP BY
                                partition_group
                        ) u
                        GROUP BY
                            partition_group',
                    $partition_field,
                    $lijst['id']));
                break;

            default:
                throw new \LogicException('Invalid list type');
        }

        // If you didn't particularly partition by anything, there will only be one row :)
        if ($partition_by === null)
            return count($rows) === 1 ? (int) $rows[0]['cnt'] : 0;

        // Convert the partition-count rows into a dictionary
        $partitions = [];

        foreach ($rows as $row)
            $partitions[$row['partition_group']] = (int) $row['cnt'];

        ksort($partitions);

        return $partitions;
    }

    public function is_subscribed(DataIterMailinglist $list, DataIterMember $member)
    {
        switch ($list['type'])
        {
            case DataModelMailinglist::TYPE_OPT_IN:
                try {
                    return $this->get_for_member($list, $member)->is_active();
                } catch (NotFoundException $e) {
                    return false;
                }

            case DataModelMailinglist::TYPE_OPT_OUT:
                $count = $this->db->query_value(sprintf('
                    SELECT
                        COUNT(o.id)
                    FROM
                        mailinglijsten_opt_out o
                    WHERE
                        o.mailinglijst_id = %d
                        AND o.lid_id = %d
                        AND o.opgezegd_op <= NOW()',
                    $list['id'], $member['id']));
                return $count === 0;
        }
    }

    public function get_for_member(DataIterMailinglist $list, DataIterMember $member)
    {
        if ($list->get('type') != DataModelMailinglist::TYPE_OPT_IN)
            throw new \LogicException('This type of mailing list does not support explicit subscriptions');

        $iter = $this->find_one([
            'mailinglijst_id' => $list['id'],
            'lid_id' => $member['id'],
            new DatabaseLiteral('opgezegd_op IS NULL or opgezegd_op > NOW()')
        ]);

        if (!$iter)
            throw new NotFoundException('This member is not subscribed to the mailing list');

        return $iter;
    }

    public function subscribe_guest(DataIterMailinglist $list, $naam, $email)
    {
        $result = $this->db->insert('mailinglijsten_abonnementen', array(
            'abonnement_id' => sha1(uniqid('', true)),
            'naam' => $naam,
            'email' => $email,
            'mailinglijst_id' => intval($list['id'])
        ));

        $this->_dispatch_changed($list, $email);

        return $result;
    }

    public function subscribe_member(DataIterMailinglist $list, DataIterMember $member)
    {
        if ($this->is_subscribed($list, $member))
            return;

        switch ($list['type'])
        {
            // Opt in list: add a subscription to the table
            case DataModelMailinglist::TYPE_OPT_IN:
                $this->db->insert('mailinglijsten_abonnementen', array(
                    'abonnement_id' => sha1(uniqid('', true)),
                    'lid_id' => $member->get_id(),
                    'mailinglijst_id' => intval($list['id'])
                ));
                break;

            // Opt out list: remove any opt-out entries from the table
            case DataModelMailinglist::TYPE_OPT_OUT:
                $this->db->delete('mailinglijsten_opt_out',
                    sprintf('lid_id = %d AND mailinglijst_id = %d',
                        $member->get_id(), $list['id']));
                break;

            default:
                throw new \RuntimeException('Subscribing to unknown list type not supported');
        }

        $this->_dispatch_changed($list, $this->_member_email($member));

        $this->mailinglistModel->send_subscription_mail($list, $member->get_full_name(ignorePrivacy: true), $member['email']);
    }

    public function unsubscribe_member(DataIter $lijst, DataIterMember $member)
    {
        switch ($lijst->get('type'))
        {
            // For opt-in lists: find the abonnement and delete it.
            case DataModelMailinglist::TYPE_OPT_IN:
                // Find the abonnement id
                $abonnement_id = $this->get_for_member($lijst, $member);

                // and unsubscribe using that id
                return $this->cancel_subscription($abonnement_id);

            // For opt-out lists: add an opt-out entry.
            case DataModelMailinglist::TYPE_OPT_OUT:
                $data = array(
                    'mailinglijst_id' => intval($lijst['id']),
                    'lid_id' => intval($member['id'])
                );

                $result = $this->db->insert('mailinglijsten_opt_out', $data);
                $this->_dispatch_changed($lijst, $this->_member_email($member));
                return $result;
        }
    }

    public function cancel_subscription(DataIterMailinglistSubscription $subscription)
    {
        if (!$subscription->is_active())
            return;

        $subscription['opgezegd_op'] = (new \DateTime())->format('Y-m-d H:i:s');

        // Opt-out lists: unsubscribe_member lets others know of the change
        if ($this->_is_opt_out_subscription_id($subscription['id']))
            return $this->unsubscribe_member($subscription['mailinglist'], $subscription['lid']);

        $result = $this->update($subscription);

        $email = $subscription['lid_id'] ? $this->_member_email($subscription['lid']) : $subscription['email'];
        $this->_dispatch_changed($subscription['mailinglist'], $email);

        return $result;
    }

    public function get_member_for_iter(DataIterMailinglistSubscription $iter)
    {
        if ($iter['lid__id']) {
            $data = [];

            foreach ($iter->data as $k => $v)
                if (str_starts_with($k, 'lid__'))
                    $data[substr($k, strlen('lid__'))] = $v;

            return $this->memberModel->new_iter($data);
        } if ($iter['lid_id']) {
            return $this->memberModel->get_iter($iter['lid_id']);
        } else {
            return null;
        }
    }

    public function get_mailinglist_for_iter(DataIterMailinglistSubscription $iter)
    {
        return $this->mailinglistModel->get_iter($iter['mailinglijst_id']);
    }
}
