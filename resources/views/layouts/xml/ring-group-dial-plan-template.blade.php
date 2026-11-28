<extension name="{{ $ring_group->ring_group_name }}" continue="" uuid="{{ $ring_group->dialplan_uuid }}">
	<condition field="destination_number" expression="^{{ $ring_group->ring_group_extension }}$">
		<action application="ring_ready" data=""/>
	    <action application="set" data="ring_group_uuid={{ $ring_group->ring_group_uuid }}"/>
	@if($ring_group->ring_group_strategy === 'simultaneous' && filled($ring_group->ring_group_fail_on_single_reject))
	        <action application="set" data="ring_group_fail_on_single_reject={{ $ring_group->ring_group_fail_on_single_reject }}"/>
	@endif
        <action application="lua" data="app.lua ring_groups"/>
    </condition>
</extension>
