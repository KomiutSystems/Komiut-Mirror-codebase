#!/usr/bin/env bash
# Owner only: discovers Frankfurt app networking, then provisions the routing host.
# Run on Linux or AWS CloudShell with the complete infra/routing bundle.
# Set ROUTING_APP_SG_NAME when the fleet shares several groups, or ROUTING_SUBNET_NAME to select a public subnet by Name tag.
set -euo pipefail
[[ ${I_AM_THE_OWNER:-} == 1 ]] || { printf 'Refusing AWS access: set I_AM_THE_OWNER=1 as the owner.\n' >&2; exit 1; }
command -v uname >/dev/null || { printf 'Missing prerequisite: uname\n' >&2; exit 1; }
[[ $(uname -s) == Linux ]] || { printf 'Run on Linux or AWS CloudShell; native Windows/Git Bash is unsupported.\n' >&2; exit 1; }
umask 077
for tool in aws python3 bash mktemp; do
    command -v "$tool" >/dev/null || { printf 'Missing prerequisite: %s\n' "$tool" >&2; exit 1; }
done
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
region=eu-central-1
asg=komiut-prod-asg
name=komiut-prod-routing
role=komiut-prod-routing-ssm
profile=komiut-prod-routing-ssm
sg_name=komiut-prod-routing
alarm=komiut-prod-routing-system-recover
ssm_policy=arn:aws:iam::aws:policy/AmazonSSMManagedInstanceCore
url_parameter=/komiut/prod/ROUTING_URL
driver_parameter=/komiut/prod/ROUTING_DRIVER
work=$(mktemp -d /tmp/komiut-routing-provision.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT

aws_region() {
    printf '+ aws --region %q ' "$region" >&2
    printf '%q ' "$@" >&2
    printf '\n' >&2
    aws --region "$region" --no-cli-pager --no-cli-auto-prompt "$@"
}

optional_iam() {
    local output=$1
    shift
    if aws_region "$@" --output json >"$output" 2>"$work/iam-error"; then
        cat "$work/iam-error" >&2
    elif grep -q '(NoSuchEntity)' "$work/iam-error"; then
        printf 'null\n' >"$output"
    else
        cat "$work/iam-error" >&2
        exit 1
    fi
}

aws_region autoscaling describe-auto-scaling-groups --auto-scaling-group-names "$asg" --output json >"$work/asg.json"
python3 - "$work/asg.json" <<'PY' >"$work/app-ids"
import json, sys
groups = json.load(open(sys.argv[1]))["AutoScalingGroups"]
if len(groups) != 1:
    raise SystemExit("Expected exactly one komiut-prod-asg")
ids = [i["InstanceId"] for i in groups[0]["Instances"] if i["LifecycleState"] == "InService" and i["HealthStatus"] == "Healthy"]
if not ids:
    raise SystemExit("No healthy InService app instance; refusing to guess the network")
print("\n".join(sorted(ids)))
PY
mapfile -t app_ids <"$work/app-ids"
aws_region ec2 describe-instances --instance-ids "${app_ids[@]}" --output json >"$work/apps.json"
python3 - "$work/apps.json" "${ROUTING_APP_SG_NAME:-}" <<'PY' >"$work/app-network"
import json, sys
instances = [i for r in json.load(open(sys.argv[1]))["Reservations"] for i in r["Instances"]]
if not instances or any(i["State"]["Name"] != "running" for i in instances):
    raise SystemExit("Every selected app instance must be running")
vpcs = {i["VpcId"] for i in instances}
if len(vpcs) != 1:
    raise SystemExit("App fleet spans several VPCs; refusing ambiguous discovery")
groups = set.intersection(*(set(g["GroupId"] for g in i["SecurityGroups"]) for i in instances))
names = {g["GroupId"]: g["GroupName"] for i in instances for g in i["SecurityGroups"]}
if sys.argv[2]:
    groups = {g for g in groups if names[g] == sys.argv[2]}
if len(groups) != 1:
    raise SystemExit("Set ROUTING_APP_SG_NAME to the exact name of one security group shared by every app instance")
first = min(instances, key=lambda i: i["InstanceId"])
print(next(iter(vpcs)))
print(next(iter(groups)))
print(first["SubnetId"])
PY
mapfile -t app_network <"$work/app-network"
vpc=${app_network[0]}
app_sg=${app_network[1]}
subnet=${app_network[2]}
if [[ -n ${ROUTING_SUBNET_NAME:-} ]]; then
    aws_region ec2 describe-subnets --filters "Name=vpc-id,Values=$vpc" "Name=tag:Name,Values=$ROUTING_SUBNET_NAME" --output json >"$work/subnets.json"
else
    aws_region ec2 describe-subnets --subnet-ids "$subnet" --output json >"$work/subnets.json"
fi
aws_region ec2 describe-route-tables --filters "Name=vpc-id,Values=$vpc" --output json >"$work/routes.json"
python3 - "$work/subnets.json" "$work/routes.json" "$vpc" "${ROUTING_SUBNET_NAME:-}" <<'PY' >"$work/public-network"
import json, sys
subnets = json.load(open(sys.argv[1]))["Subnets"]
if len(subnets) != 1 or subnets[0]["VpcId"] != sys.argv[3] or subnets[0]["State"] != "available" or subnets[0]["AvailableIpAddressCount"] < 1:
    raise SystemExit("Expected one available subnet in the app VPC")
if sys.argv[4] and {t["Key"]: t["Value"] for t in subnets[0].get("Tags", [])}.get("Name") != sys.argv[4]:
    raise SystemExit("ROUTING_SUBNET_NAME must be an exact Name tag, not a wildcard")
subnet = subnets[0]["SubnetId"]
tables = json.load(open(sys.argv[2]))["RouteTables"]
selected = [t for t in tables if any(a.get("SubnetId") == subnet for a in t["Associations"])]
if not selected:
    selected = [t for t in tables if any(a.get("Main") for a in t["Associations"])]
if len(selected) != 1:
    raise SystemExit("Could not determine the subnet's effective route table")
gateways = {r["GatewayId"] for r in selected[0]["Routes"] if r.get("DestinationCidrBlock") == "0.0.0.0/0" and r.get("State") == "active" and r.get("GatewayId", "").startswith("igw-")}
if len(gateways) != 1:
    raise SystemExit("Subnet lacks an active IPv4 default route to an internet gateway; choose ROUTING_SUBNET_NAME")
print(subnet)
print(next(iter(gateways)))
PY
mapfile -t public_network <"$work/public-network"
subnet=${public_network[0]}
gateway=${public_network[1]}
aws_region ec2 describe-internet-gateways --internet-gateway-ids "$gateway" --output json >"$work/gateway.json"
python3 - "$work/gateway.json" "$vpc" <<'PY'
import json, sys
gateways = json.load(open(sys.argv[1]))["InternetGateways"]
if len(gateways) != 1 or not any(a["VpcId"] == sys.argv[2] and a["State"] == "available" for a in gateways[0]["Attachments"]):
    raise SystemExit("The subnet's internet gateway is not attached to the app VPC")
PY

ami=$(aws_region ssm get-parameter --name /aws/service/ami-amazon-linux-latest/al2023-ami-kernel-default-arm64 --query Parameter.Value --output text)
aws_region ec2 describe-images --owners amazon --image-ids "$ami" --output json >"$work/image.json"
root_device=$(python3 - "$work/image.json" <<'PY'
import json, sys
images = json.load(open(sys.argv[1]))["Images"]
if len(images) != 1 or images[0]["Architecture"] != "arm64" or images[0]["State"] != "available" or images[0]["RootDeviceType"] != "ebs":
    raise SystemExit("The public parameter did not resolve to an available Amazon arm64 EBS AMI")
image = images[0]
root = [b for b in image["BlockDeviceMappings"] if b["DeviceName"] == image["RootDeviceName"]]
if len(root) != 1 or root[0]["Ebs"].get("VolumeSize", 0) > 12:
    raise SystemExit("AMI root snapshot does not fit the planned 12 GB volume")
print(image["RootDeviceName"])
PY
)
aws_region ec2 describe-security-groups --filters "Name=vpc-id,Values=$vpc" "Name=group-name,Values=$sg_name" --output json >"$work/sg.json"
optional_iam "$work/role.json" iam get-role --role-name "$role"
optional_iam "$work/profile.json" iam get-instance-profile --instance-profile-name "$profile"
aws_region ec2 describe-instances --filters "Name=vpc-id,Values=$vpc" "Name=tag:Name,Values=$name" 'Name=instance-state-name,Values=pending,running,stopping,stopped' --output json >"$work/routing.json"
aws_region ssm get-parameters --names "$url_parameter" "$driver_parameter" --output json >"$work/parameters.json"
aws_region cloudwatch describe-alarms --alarm-names "$alarm" --alarm-types MetricAlarm CompositeAlarm --output json >"$work/alarm.json"
python3 - "$work" "$app_sg" "$subnet" "$role" "$profile" "$region" <<'PY' >"$work/actions"
import json, pathlib, sys
root, app_sg, subnet, role_name, profile_name, region = pathlib.Path(sys.argv[1]), *sys.argv[2:]
def load(name):
    return json.loads((root / (name + ".json")).read_text())
def owned(resource):
    if {t["Key"]: t["Value"] for t in resource.get("Tags", [])}.get("ManagedBy") != "komiut-routing":
        raise SystemExit("Existing named resource lacks ManagedBy=komiut-routing; inspect it manually")
groups = load("sg")["SecurityGroups"]
if len(groups) > 1:
    raise SystemExit("Multiple routing security groups found")
ingress_needed = True
if groups:
    owned(groups[0])
    rules = groups[0]["IpPermissions"]
    for rule in rules:
        if rule["IpProtocol"] != "tcp" or rule.get("FromPort") != 5000 or rule.get("ToPort") != 5000 or rule.get("IpRanges") or rule.get("Ipv6Ranges") or rule.get("PrefixListIds") or len(rule.get("UserIdGroupPairs", [])) != 1 or rule["UserIdGroupPairs"][0]["GroupId"] != app_sg:
            raise SystemExit("Existing routing security group has unexpected inbound access; no rules were changed")
    ingress_needed = not rules
role = load("role")
trust = {"Version": "2012-10-17", "Statement": [{"Effect": "Allow", "Principal": {"Service": "ec2.amazonaws.com"}, "Action": "sts:AssumeRole"}]}
if role:
    owned(role["Role"])
    actual = role["Role"]["AssumeRolePolicyDocument"]
    for statement in actual.get("Statement", []):
        statement.pop("Sid", None)
    if actual != trust:
        raise SystemExit("Existing routing role has unexpected trust; refusing to modify it")
(root / "trust.json").write_text(json.dumps(trust))
profile = load("profile")
profile_has_role = False
if profile:
    owned(profile["InstanceProfile"])
    roles = profile["InstanceProfile"]["Roles"]
    if roles and [r["RoleName"] for r in roles] != [role_name]:
        raise SystemExit("Routing instance profile contains an unexpected role")
    profile_has_role = bool(roles)
instances = [i for r in load("routing")["Reservations"] for i in r["Instances"]]
if len(instances) > 1:
    raise SystemExit("Multiple named routing instances exist; refusing another launch")
instance = instances[0] if instances else None
if instance:
    owned(instance)
    if instance["State"]["Name"] not in ("pending", "running") or instance["InstanceType"] != "t4g.small" or instance["Architecture"] != "arm64" or instance["SubnetId"] != subnet or not groups or {g["GroupId"] for g in instance["SecurityGroups"]} != {groups[0]["GroupId"]} or not instance.get("IamInstanceProfile", {}).get("Arn", "").endswith("instance-profile/" + profile_name):
        raise SystemExit("Existing routing instance differs from the plan; inspect it manually")
    if instance["State"]["Name"] == "running" and not instance.get("PublicIpAddress"):
        raise SystemExit("Existing routing instance has no public IPv4 for SSM and Geofabrik")
parameters = {p["Name"]: p["Value"] for p in load("parameters")["Parameters"]}
url = parameters.get("/komiut/prod/ROUTING_URL")
driver = parameters.get("/komiut/prod/ROUTING_DRIVER")
if driver is not None and driver not in ("estimate", "osrm"):
    raise SystemExit("Existing ROUTING_DRIVER is neither estimate nor osrm")
if url is not None and (not instance or url != "http://" + instance.get("PrivateIpAddress", "") + ":5000"):
    raise SystemExit("Existing ROUTING_URL does not match the discovered routing instance; it will not be overwritten")
if driver == "osrm" and url is None:
    raise SystemExit("ROUTING_DRIVER=osrm without ROUTING_URL requires owner review")
alarms = load("alarm")
metrics = alarms.get("MetricAlarms", [])
if alarms.get("CompositeAlarms") or len(metrics) > 1:
    raise SystemExit("Unexpected existing routing alarm; it will not be overwritten")
if metrics:
    expected = {
        "Namespace": "AWS/EC2", "MetricName": "StatusCheckFailed_System", "Statistic": "Maximum",
        "Period": 60, "EvaluationPeriods": 2, "DatapointsToAlarm": 2, "Threshold": 1,
        "ComparisonOperator": "GreaterThanOrEqualToThreshold", "TreatMissingData": "missing",
        "AlarmActions": [f"arn:aws:automate:{region}:ec2:recover"], "ActionsEnabled": True,
        "OKActions": [], "InsufficientDataActions": [],
        "Dimensions": [{"Name": "InstanceId", "Value": instance["InstanceId"] if instance else ""}],
    }
    if not instance or any(metrics[0].get(key) != value for key, value in expected.items()):
        raise SystemExit("Existing routing alarm differs from the plan; it will not be overwritten")
print(groups[0]["GroupId"] if groups else "")
print(int(ingress_needed))
print(int(role is None))
print(int(profile is None))
print(int(not profile_has_role))
print(instance["InstanceId"] if instance else "")
print(int(url is None))
print(int(driver is None))
print(driver or "estimate (create)")
print(int(not metrics))
PY
mapfile -t actions <"$work/actions"
sg=${actions[0]}
instance=${actions[5]}
if [[ -n $instance ]]; then
    volume=$(python3 - "$work/routing.json" <<'PY'
import json, sys
instance = next(i for r in json.load(open(sys.argv[1]))["Reservations"] for i in r["Instances"])
volumes = [b["Ebs"]["VolumeId"] for b in instance["BlockDeviceMappings"] if b["DeviceName"] == instance["RootDeviceName"] and "Ebs" in b]
if len(volumes) != 1:
    raise SystemExit("Expected one EBS root volume on the existing routing instance")
print(volumes[0])
PY
)
    aws_region ec2 describe-volumes --volume-ids "$volume" --output json >"$work/volume.json"
    aws_region ec2 describe-instance-credit-specifications --instance-ids "$instance" --output json >"$work/credits.json"
    python3 - "$work/volume.json" "$work/credits.json" <<'PY'
import json, sys
volumes = json.load(open(sys.argv[1]))["Volumes"]
credits = json.load(open(sys.argv[2]))["InstanceCreditSpecifications"]
if len(volumes) != 1 or volumes[0]["Size"] != 12 or volumes[0]["VolumeType"] != "gp3" or not volumes[0]["Encrypted"]:
    raise SystemExit("Existing routing root volume differs from encrypted 12 GB gp3")
if len(credits) != 1 or credits[0]["CpuCredits"] != "standard":
    raise SystemExit("Existing routing instance is not using standard CPU credits")
PY
fi
bash "$SCRIPT_DIR/package-user-data.sh" "$work/user-data.gz"
printf '\nProvisioning plan in %s:\n' "$region"
printf '  App ASG: %s; VPC: %s; public subnet: %s; internet gateway: %s\n' "$asg" "$vpc" "$subnet" "$gateway"
printf '  Routing SG: %s (%s); inbound TCP 5000 only from %s\n' "$sg_name" "${sg:-create}" "$app_sg"
printf '  IAM role/profile: %s / %s; attach %s\n' "$role" "$profile" "$ssm_policy"
printf '  Instance: %s; t4g.small; standard credits; encrypted 12 GB gp3; public IPv4\n' "${instance:-create}"
printf '  New launches use AL2023 arm64 AMI %s; existing instances keep their image.\n' "$ami"
printf '  Bootstrap: complete gzip bundle; alarm: %s, StatusCheckFailed_System -> EC2 recover\n' "$alarm"
printf '  SSM: create missing ROUTING_URL from the private IP; ROUTING_DRIVER: %s (existing values preserved)\n\n' "${actions[8]}"

if [[ ${actions[2]} == 1 ]]; then
    aws_region iam create-role --role-name "$role" --assume-role-policy-document "file://$work/trust.json" --tags Key=ManagedBy,Value=komiut-routing Key=Name,Value="$name" >/dev/null
fi
aws_region iam attach-role-policy --role-name "$role" --policy-arn "$ssm_policy"
if [[ ${actions[3]} == 1 ]]; then
    aws_region iam create-instance-profile --instance-profile-name "$profile" --tags Key=ManagedBy,Value=komiut-routing Key=Name,Value="$name" >/dev/null
fi
if [[ ${actions[4]} == 1 ]]; then
    aws_region iam add-role-to-instance-profile --instance-profile-name "$profile" --role-name "$role"
fi
aws_region iam wait instance-profile-exists --instance-profile-name "$profile"
if [[ -z $sg ]]; then
    sg=$(aws_region ec2 create-security-group --group-name "$sg_name" --description 'Komiut routing: app SG to TCP 5000 only' --vpc-id "$vpc" \
        --tag-specifications "ResourceType=security-group,Tags=[{Key=Name,Value=$name},{Key=ManagedBy,Value=komiut-routing}]" --query GroupId --output text)
fi
if [[ ${actions[1]} == 1 ]]; then
    aws_region ec2 authorize-security-group-ingress --group-id "$sg" \
        --ip-permissions "IpProtocol=tcp,FromPort=5000,ToPort=5000,UserIdGroupPairs=[{GroupId=$app_sg}]" >/dev/null
fi
if [[ -z $instance ]]; then
    token=$(python3 -c 'import hashlib,sys; print(hashlib.sha256(":".join(sys.argv[1:]).encode()).hexdigest())' "$region" "$vpc" "$name")
    for attempt in {1..12}; do
        if aws_region ec2 run-instances --image-id "$ami" --instance-type t4g.small --count 1 --client-token "$token" \
            --iam-instance-profile "Name=$profile" --credit-specification CpuCredits=standard \
            --network-interfaces "DeviceIndex=0,SubnetId=$subnet,Groups=[$sg],AssociatePublicIpAddress=true,DeleteOnTermination=true" \
            --block-device-mappings "DeviceName=$root_device,Ebs={VolumeSize=12,VolumeType=gp3,Encrypted=true,DeleteOnTermination=true}" \
            --metadata-options HttpTokens=required,HttpEndpoint=enabled --user-data "fileb://$work/user-data.gz" \
            --tag-specifications "ResourceType=instance,Tags=[{Key=Name,Value=$name},{Key=ManagedBy,Value=komiut-routing}]" \
                "ResourceType=volume,Tags=[{Key=Name,Value=$name},{Key=ManagedBy,Value=komiut-routing}]" \
            --query 'Instances[0].InstanceId' --output text >"$work/instance-id" 2>"$work/launch-error"; then
            cat "$work/launch-error" >&2
            instance=$(cat "$work/instance-id")
            break
        fi
        cat "$work/launch-error" >&2
        if ! grep -qi 'Invalid IAM Instance Profile' "$work/launch-error" || (( attempt == 12 )); then
            exit 1
        fi
        sleep 5
    done
fi
aws_region ec2 wait instance-running --instance-ids "$instance"
private_ip=$(aws_region ec2 describe-instances --instance-ids "$instance" --query 'Reservations[0].Instances[0].PrivateIpAddress' --output text)
python3 - "$private_ip" <<'PY'
import ipaddress, sys
if ipaddress.ip_address(sys.argv[1]).version != 4:
    raise SystemExit("Expected a private IPv4 address")
PY
if [[ ${actions[9]} == 1 ]]; then
    aws_region cloudwatch put-metric-alarm --alarm-name "$alarm" --alarm-description 'Recover the Komiut routing instance after system status-check failures' \
        --namespace AWS/EC2 --metric-name StatusCheckFailed_System --dimensions "Name=InstanceId,Value=$instance" \
        --statistic Maximum --period 60 --evaluation-periods 2 --datapoints-to-alarm 2 --threshold 1 \
        --comparison-operator GreaterThanOrEqualToThreshold --treat-missing-data missing \
        --alarm-actions "arn:aws:automate:$region:ec2:recover" --tags Key=ManagedBy,Value=komiut-routing
fi
if [[ ${actions[6]} == 1 ]]; then
    aws_region ssm put-parameter --name "$url_parameter" --type String --value "http://$private_ip:5000" >/dev/null
fi
if [[ ${actions[7]} == 1 ]]; then
    aws_region ssm put-parameter --name "$driver_parameter" --type String --value estimate >/dev/null
fi
printf 'Provisioned %s at http://%s:5000; bootstrap may still be running.\n' "$instance" "$private_ip"
printf 'Run the manual checks in user-data.sh before the owner enables ROUTING_DRIVER=osrm.\n'
