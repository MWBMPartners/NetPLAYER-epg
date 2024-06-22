#Processing of Sky UK Metadata

#https://chat.openai.com/share/c43d77ed-aed3-419e-9d57-92bca4a6e29f

#List of Channels
#   Regions
#       Format - https://awk.epgsky.com/hawk/linear/services/4101/<Region>
#       West Anglia - https://awk.epgsky.com/hawk/linear/services/4101/25
#       London - https://awk.epgsky.com/hawk/linear/services/4101/1

#Channel EPG
#   https://awk.epgsky.com/hawk/linear/schedule/<Date>/<CommaSeparatedSID>
#       Where
#           <Date> = date in format YYYYMMDD
#           <CommaSeparatedSID> = list of channel SIDs (from Regional JSON). Each new SID separated by a comma (no spaces)


#Reference:
#   Regional Mapping Codes
#       01 = London (Crystal Palace TX)
#       02 = Anglia East (Sudbury)
#       03 = Central West/West Midlands (Sutton Coldfield)
