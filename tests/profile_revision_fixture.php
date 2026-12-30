<?php
declare(strict_types=1);

function renderedProfileRevision(\SprechstundenManager\PortalStore $store,int $id,string $route='profiles'):string {
    $html=\SprechstundenManager\PortalController::profileFields($store,$id,$route);
    if(!preg_match('/name="profile_revision" value="([a-f0-9]{64})"/',$html,$match))throw new RuntimeException('missing profile revision');
    return $match[1];
}
