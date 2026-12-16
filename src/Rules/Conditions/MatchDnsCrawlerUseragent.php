<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Net\DNS;

class MatchDnsCrawlerUseragent extends MatchRequestUseragent {

	public const SLUG = 'match_dns_crawler_useragent';

	protected function execConditionCheck() :bool {
		// IP ranges and cached identities have already been checked. A missing resolver isn't evidence of a fake.
		// Another plugin may load an older, unprefixed WordPress Services (before 3.17.9) without this check.
		return parent::execConditionCheck()
			   // @phpstan-ignore function.alreadyNarrowedType
			   && ( !\method_exists( DNS::class, 'MissingVerificationFunctions' )
					|| DNS::MissingVerificationFunctions( (int)Services::IP()->getIpVersion( $this->req->ip ) ) === [] );
	}
}
